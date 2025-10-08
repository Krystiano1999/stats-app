<?php

declare(strict_types=1);

namespace App\Application\Club;

use App\Application\Club\Enum\FixtureWindow;
use App\Infrastructure\ApiFootball\ApiClient;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Arr;
use function array_map;
use function is_numeric;
use function is_string;
use function now;
use function preg_replace;
use function sprintf;
use function str_replace;

final class ClubDeepReadService
{
    private const CACHE_PREFIX = 'apifootball:';

    private const FIXTURE_LIMIT = 5;

    public function __construct(
        private readonly ApiClient $apiClient,
        private readonly CacheRepository $cache
    ) {
    }

    /**
     * @param array<string, mixed> $teamPayload
     * @return array<string, mixed>
     */
    public function buildTeamAggregate(array $teamPayload, int $leagueId, int $season): array
    {
        $team = (array) Arr::get($teamPayload, 'team', []);
        $teamId = (int) Arr::get($team, 'id', 0);

        $identity = [
            'id' => $teamId,
            'name' => (string) Arr::get($team, 'name', ''),
            'logo' => Arr::get($team, 'logo'),
        ];

        $snapshot = $this->cache->remember(
            $this->cacheKey(sprintf('club:snapshot:%d:%d:%d', $teamId, $leagueId, $season)),
            now()->addDay(),
            function () use ($teamId, $leagueId, $season): array {
                return [
                    'stats' => $this->fetchTeamStatistics($teamId, $leagueId, $season),
                    'recent' => $this->fetchFixtures($teamId, $season, FixtureWindow::Recent),
                    'upcoming' => $this->fetchFixtures($teamId, $season, FixtureWindow::Upcoming),
                ];
            }
        );

        return $identity + $snapshot;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchFixtures(int $teamId, int $season, FixtureWindow $window): array
    {
        $suffix = $window === FixtureWindow::Recent ? 'recent' : 'upcoming';

        return $this->cache->remember(
            $this->cacheKey(sprintf('club:%d:%d:%s', $teamId, $season, $suffix)),
            now()->addDay(),
            function () use ($teamId, $season, $window): array {
                $query = [
                    'team' => $teamId,
                    'season' => $season,
                ];

                if ($window === FixtureWindow::Recent) {
                    $query['status'] = 'FT';
                    $query['last'] = self::FIXTURE_LIMIT;
                } else {
                    $query['next'] = self::FIXTURE_LIMIT;
                }

                /** @var array<int, array<string, mixed>> $fixtures */
                $fixtures = $this->apiClient->get('/fixtures', $query);

                return array_map(
                    fn (array $fixture): array => $this->hydrateFixture($fixture),
                    $fixtures
                );
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchTeamStatistics(int $teamId, int $leagueId, int $season): array
    {
        return $this->cache->remember(
            $this->cacheKey(sprintf('team:stats:%d:%d:%d', $teamId, $leagueId, $season)),
            now()->addDay(),
            function () use ($teamId, $leagueId, $season): array {
                /** @var array<string, mixed> $statistics */
                $statistics = $this->apiClient->get('/teams/statistics', [
                    'team' => $teamId,
                    'league' => $leagueId,
                    'season' => $season,
                ]);

                return $statistics;
            }
        );
    }

    /**
     * @param array<string, mixed> $fixture
     * @return array<string, mixed>
     */
    private function hydrateFixture(array $fixture): array
    {
        $fixtureInfo = (array) Arr::get($fixture, 'fixture', []);
        $fixtureId = (int) Arr::get($fixtureInfo, 'id', 0);
        $teams = (array) Arr::get($fixture, 'teams', []);
        $league = (array) Arr::get($fixture, 'league', []);

        $details = $this->fetchFixtureDetails($fixtureId);
        $statistics = $details['statistics'];

        $homeTeam = (array) Arr::get($teams, 'home', []);
        $awayTeam = (array) Arr::get($teams, 'away', []);
        $homeId = (int) Arr::get($homeTeam, 'id', 0);
        $awayId = (int) Arr::get($awayTeam, 'id', 0);

        $score = (array) Arr::get($fixture, 'score.fulltime', Arr::get($fixture, 'goals', []));

        return [
            'id' => $fixtureId,
            'date' => Arr::get($fixtureInfo, 'date'),
            'round' => Arr::get($league, 'round'),
            'status' => Arr::get($fixtureInfo, 'status.long'),
            'teams' => [
                'home' => $this->mapFixtureTeam($homeTeam),
                'away' => $this->mapFixtureTeam($awayTeam),
            ],
            'score' => [
                'home' => Arr::get($score, 'home'),
                'away' => Arr::get($score, 'away'),
            ],
            'possession' => [
                'home' => $statistics[$homeId]['possession'] ?? null,
                'away' => $statistics[$awayId]['possession'] ?? null,
            ],
            'corners' => [
                'home' => $statistics[$homeId]['corners'] ?? null,
                'away' => $statistics[$awayId]['corners'] ?? null,
            ],
            'players' => $details['players'],
            'lineups' => $details['lineups'],
            'events' => $details['events'],
        ];
    }

    /**
     * @param array<string, mixed> $team
     * @return array<string, mixed>
     */
    private function mapFixtureTeam(array $team): array
    {
        return [
            'id' => (int) Arr::get($team, 'id', 0),
            'name' => Arr::get($team, 'name'),
            'logo' => Arr::get($team, 'logo'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchFixtureDetails(int $fixtureId): array
    {
        return $this->cache->remember(
            $this->cacheKey(sprintf('fixture:details:%d', $fixtureId)),
            now()->addDay(),
            function () use ($fixtureId): array {
                /** @var array<int, mixed> $playersPayload */
                $playersPayload = $this->apiClient->get('/fixtures/players', [
                    'fixture' => $fixtureId,
                ]);

                /** @var array<int, mixed> $statisticsPayload */
                $statisticsPayload = $this->apiClient->get('/fixtures/statistics', [
                    'fixture' => $fixtureId,
                ]);

                /** @var array<int, mixed> $lineupsPayload */
                $lineupsPayload = $this->apiClient->get('/fixtures/lineups', [
                    'fixture' => $fixtureId,
                ]);

                /** @var array<int, mixed> $eventsPayload */
                $eventsPayload = $this->apiClient->get('/fixtures/events', [
                    'fixture' => $fixtureId,
                ]);

                return [
                    'players' => $this->mapPlayers($playersPayload),
                    'statistics' => $this->mapFixtureStatistics($statisticsPayload),
                    'lineups' => $this->mapLineups($lineupsPayload),
                    'events' => $this->mapEvents($eventsPayload),
                ];
            }
        );
    }

    /**
     * @param array<int, mixed> $playersPayload
     * @return array<int, array<string, mixed>>
     */
    private function mapPlayers(array $playersPayload): array
    {
        $players = [];

        foreach ($playersPayload as $teamBlock) {
            $team = (array) Arr::get($teamBlock, 'team', []);
            $teamId = (int) Arr::get($team, 'id', 0);
            $teamName = Arr::get($team, 'name');

            foreach ((array) Arr::get($teamBlock, 'players', []) as $playerBlock) {
                $player = (array) Arr::get($playerBlock, 'player', []);
                $stats = (array) Arr::get($playerBlock, 'statistics.0', []);

                $players[] = [
                    'team' => [
                        'id' => $teamId,
                        'name' => $teamName,
                    ],
                    'player' => [
                        'id' => (int) Arr::get($player, 'id', 0),
                        'name' => Arr::get($player, 'name'),
                        'number' => Arr::get($player, 'number'),
                        'position' => Arr::get($player, 'position'),
                    ],
                    'statistics' => [
                        'minutes' => Arr::get($stats, 'games.minutes'),
                        'fouls_committed' => Arr::get($stats, 'fouls.committed'),
                        'fouls_drawn' => Arr::get($stats, 'fouls.drawn'),
                        'shots_total' => Arr::get($stats, 'shots.total'),
                        'shots_on_target' => Arr::get($stats, 'shots.on'),
                        'yellow_cards' => Arr::get($stats, 'cards.yellow'),
                    ],
                ];
            }
        }

        return $players;
    }

    /**
     * @param array<int, mixed> $statisticsPayload
     * @return array<int, array<string, mixed>>
     */
    private function mapFixtureStatistics(array $statisticsPayload): array
    {
        $statistics = [];

        foreach ($statisticsPayload as $teamStats) {
            $team = (array) Arr::get($teamStats, 'team', []);
            $teamId = (int) Arr::get($team, 'id', 0);

            $statBucket = [
                'possession' => null,
                'corners' => null,
            ];

            foreach ((array) Arr::get($teamStats, 'statistics', []) as $stat) {
                $type = (string) Arr::get($stat, 'type', '');
                $value = Arr::get($stat, 'value');

                if ($type === 'Ball Possession') {
                    $statBucket['possession'] = $this->parsePercentage($value);
                }

                if ($type === 'Corner Kicks') {
                    $statBucket['corners'] = $this->parseInteger($value);
                }
            }

            $statistics[$teamId] = $statBucket;
        }

        return $statistics;
    }

    /**
     * @param array<int, mixed> $lineupsPayload
     * @return array<int, array<string, mixed>>
     */
    private function mapLineups(array $lineupsPayload): array
    {
        return array_map(
            function (array $lineup): array {
                return [
                    'team' => [
                        'id' => (int) Arr::get($lineup, 'team.id', 0),
                        'name' => Arr::get($lineup, 'team.name'),
                        'logo' => Arr::get($lineup, 'team.logo'),
                    ],
                    'coach' => [
                        'id' => Arr::get($lineup, 'coach.id') !== null ? (int) Arr::get($lineup, 'coach.id') : null,
                        'name' => Arr::get($lineup, 'coach.name'),
                    ],
                    'formation' => Arr::get($lineup, 'formation'),
                    'startXI' => array_map(
                        static fn (array $player): array => [
                            'id' => Arr::get($player, 'player.id') !== null ? (int) Arr::get($player, 'player.id') : null,
                            'name' => Arr::get($player, 'player.name'),
                            'number' => Arr::get($player, 'player.number'),
                            'position' => Arr::get($player, 'player.pos'),
                        ],
                        (array) Arr::get($lineup, 'startXI', [])
                    ),
                    'substitutes' => array_map(
                        static fn (array $player): array => [
                            'id' => Arr::get($player, 'player.id') !== null ? (int) Arr::get($player, 'player.id') : null,
                            'name' => Arr::get($player, 'player.name'),
                            'number' => Arr::get($player, 'player.number'),
                            'position' => Arr::get($player, 'player.pos'),
                        ],
                        (array) Arr::get($lineup, 'substitutes', [])
                    ),
                ];
            },
            $lineupsPayload
        );
    }

    /**
     * @param array<int, mixed> $eventsPayload
     * @return array<int, array<string, mixed>>
     */
    private function mapEvents(array $eventsPayload): array
    {
        return array_map(
            static function (array $event): array {
                return [
                    'time' => Arr::get($event, 'time'),
                    'team' => [
                        'id' => Arr::get($event, 'team.id') !== null ? (int) Arr::get($event, 'team.id') : null,
                        'name' => Arr::get($event, 'team.name'),
                    ],
                    'player' => [
                        'id' => Arr::get($event, 'player.id') !== null ? (int) Arr::get($event, 'player.id') : null,
                        'name' => Arr::get($event, 'player.name'),
                    ],
                    'assist' => [
                        'id' => Arr::get($event, 'assist.id') !== null ? (int) Arr::get($event, 'assist.id') : null,
                        'name' => Arr::get($event, 'assist.name'),
                    ],
                    'type' => Arr::get($event, 'type'),
                    'detail' => Arr::get($event, 'detail'),
                    'comments' => Arr::get($event, 'comments'),
                ];
            },
            $eventsPayload
        );
    }

    private function cacheKey(string $key): string
    {
        return self::CACHE_PREFIX . $key;
    }

    private function parsePercentage(mixed $value): ?float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        if (is_string($value)) {
            $numeric = str_replace('%', '', $value);
            if (is_numeric($numeric)) {
                return (float) $numeric;
            }
        }

        return null;
    }

    private function parseInteger(mixed $value): ?int
    {
        if (is_numeric($value)) {
            return (int) $value;
        }

        if (is_string($value)) {
            $numeric = preg_replace('/[^0-9]/', '', $value);
            if ($numeric !== null && $numeric !== '' && is_numeric($numeric)) {
                return (int) $numeric;
            }
        }

        return null;
    }
}
