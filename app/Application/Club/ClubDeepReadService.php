<?php

declare(strict_types=1);

namespace App\Application\Club;

use App\Infrastructure\ApiFootball\ApiClient;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use function array_map;
use function is_numeric;
use function now;
use function preg_replace;
use function sprintf;
use function str_replace;

final class ClubDeepReadService
{
    private const CACHE_TTL_DAYS = 1;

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
        $team = $teamPayload['team'] ?? [];
        $teamId = (int) ($team['id'] ?? 0);

        $snapshot = $this->cache->remember(
            $this->cacheKey("club:snapshot:{$teamId}:{$leagueId}:{$season}"),
            now()->addDays(self::CACHE_TTL_DAYS),
            function () use ($teamId, $leagueId, $season): array {
                return [
                    'stats' => $this->fetchTeamStatistics($teamId, $leagueId, $season),
                    'recent' => $this->fetchFixtures($teamId, $season, true, 5),
                    'upcoming' => $this->fetchFixtures($teamId, $season, false, 5),
                ];
            }
        );

        return [
            'id' => $teamId,
            'name' => (string) ($team['name'] ?? ''),
            'logo' => $team['logo'] ?? null,
            ...$snapshot,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchFixtures(int $teamId, int $season, bool $finished, int $limit): array
    {
        $cacheKey = $this->cacheKey(
            sprintf(
                'club:%d:%d:%s:%d',
                $teamId,
                $season,
                $finished ? 'finished' : 'upcoming',
                $limit
            )
        );

        return $this->cache->remember(
            $cacheKey,
            now()->addDays(self::CACHE_TTL_DAYS),
            function () use ($teamId, $season, $finished, $limit): array {
                $query = [
                    'team' => $teamId,
                    'season' => $season,
                ];

                if ($finished) {
                    $query['status'] = 'FT';
                    $query['last'] = $limit;
                } else {
                    $query['status'] = 'NS';
                    $query['next'] = $limit;
                }

                /** @var array<int, array<string, mixed>> $fixtures */
                $fixtures = $this->apiClient->get('/fixtures', $query);

                return array_map(
                    function (array $fixture): array {
                        return $this->buildFixturePayload($fixture);
                    },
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
            $this->cacheKey("club:stats:{$teamId}:{$leagueId}:{$season}"),
            now()->addDays(self::CACHE_TTL_DAYS),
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
    private function buildFixturePayload(array $fixture): array
    {
        $fixtureInfo = $fixture['fixture'] ?? [];
        $fixtureId = (int) ($fixtureInfo['id'] ?? 0);
        $league = $fixture['league'] ?? [];
        $teams = $fixture['teams'] ?? [];
        $score = $fixture['score']['fulltime'] ?? $fixture['goals'] ?? [];

        $details = $this->fetchFixtureDetails($fixtureId);
        $statistics = $details['statistics'];

        $home = $teams['home'] ?? [];
        $away = $teams['away'] ?? [];
        $homeId = (int) ($home['id'] ?? 0);
        $awayId = (int) ($away['id'] ?? 0);

        $homeStats = $statistics[$homeId] ?? ['possession' => null, 'corners' => null];
        $awayStats = $statistics[$awayId] ?? ['possession' => null, 'corners' => null];

        return [
            'id' => $fixtureId,
            'date' => $fixtureInfo['date'] ?? null,
            'round' => $league['round'] ?? null,
            'status' => $fixtureInfo['status']['long'] ?? null,
            'teams' => [
                'home' => [
                    'id' => $homeId,
                    'name' => $home['name'] ?? null,
                    'logo' => $home['logo'] ?? null,
                ],
                'away' => [
                    'id' => $awayId,
                    'name' => $away['name'] ?? null,
                    'logo' => $away['logo'] ?? null,
                ],
            ],
            'score' => [
                'home' => $score['home'] ?? null,
                'away' => $score['away'] ?? null,
            ],
            'possession' => [
                'home' => $homeStats['possession'],
                'away' => $awayStats['possession'],
            ],
            'corners' => [
                'home' => $homeStats['corners'],
                'away' => $awayStats['corners'],
            ],
            'players' => $details['players'],
            'lineups' => $details['lineups'],
            'events' => $details['events'],
        ];
    }

    /**
     * @return array<string, array<int|string, mixed>>
     */
    private function fetchFixtureDetails(int $fixtureId): array
    {
        return $this->cache->remember(
            $this->cacheKey("fixture:details:{$fixtureId}"),
            now()->addDays(self::CACHE_TTL_DAYS),
            function () use ($fixtureId): array {
                /** @var array<int, mixed> $players */
                $players = $this->apiClient->get('/fixtures/players', [
                    'fixture' => $fixtureId,
                ]);

                /** @var array<int, mixed> $statistics */
                $statistics = $this->apiClient->get('/fixtures/statistics', [
                    'fixture' => $fixtureId,
                ]);

                /** @var array<int, mixed> $lineups */
                $lineups = $this->apiClient->get('/fixtures/lineups', [
                    'fixture' => $fixtureId,
                ]);

                /** @var array<int, mixed> $events */
                $events = $this->apiClient->get('/fixtures/events', [
                    'fixture' => $fixtureId,
                ]);

                return [
                    'players' => $this->mapPlayers($players),
                    'statistics' => $this->mapFixtureStatistics($statistics),
                    'lineups' => $this->mapLineups($lineups),
                    'events' => $this->mapEvents($events),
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
            $team = $teamBlock['team'] ?? [];
            $teamId = (int) ($team['id'] ?? 0);
            $teamName = $team['name'] ?? null;

            foreach ($teamBlock['players'] ?? [] as $playerBlock) {
                $player = $playerBlock['player'] ?? [];
                $stats = $playerBlock['statistics'][0] ?? [];
                $players[] = [
                    'team' => [
                        'id' => $teamId,
                        'name' => $teamName,
                    ],
                    'player' => [
                        'id' => (int) ($player['id'] ?? 0),
                        'name' => $player['name'] ?? null,
                        'number' => $player['number'] ?? null,
                        'position' => $player['position'] ?? null,
                    ],
                    'statistics' => [
                        'minutes' => $stats['games']['minutes'] ?? null,
                        'fouls_committed' => $stats['fouls']['committed'] ?? null,
                        'fouls_drawn' => $stats['fouls']['drawn'] ?? null,
                        'shots_total' => $stats['shots']['total'] ?? null,
                        'shots_on_target' => $stats['shots']['on'] ?? null,
                        'yellow_cards' => $stats['cards']['yellow'] ?? null,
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
            $team = $teamStats['team'] ?? [];
            $teamId = (int) ($team['id'] ?? 0);
            $statBucket = [
                'possession' => null,
                'corners' => null,
            ];

            foreach ($teamStats['statistics'] ?? [] as $stat) {
                $type = (string) ($stat['type'] ?? '');
                $value = $stat['value'] ?? null;

                if ($value === null) {
                    continue;
                }

                if ($type === 'Ball Possession') {
                    $statBucket['possession'] = $this->normalizePercentage($value);
                }

                if ($type === 'Corner Kicks') {
                    $statBucket['corners'] = $this->normalizeInteger($value);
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
            static function (array $lineup): array {
                return [
                    'team' => [
                        'id' => (int) ($lineup['team']['id'] ?? 0),
                        'name' => $lineup['team']['name'] ?? null,
                        'logo' => $lineup['team']['logo'] ?? null,
                    ],
                    'coach' => [
                        'id' => isset($lineup['coach']['id']) ? (int) $lineup['coach']['id'] : null,
                        'name' => $lineup['coach']['name'] ?? null,
                    ],
                    'formation' => $lineup['formation'] ?? null,
                    'startXI' => array_map(
                        static fn (array $player): array => [
                            'id' => isset($player['player']['id']) ? (int) $player['player']['id'] : null,
                            'name' => $player['player']['name'] ?? null,
                            'number' => $player['player']['number'] ?? null,
                            'position' => $player['player']['pos'] ?? null,
                        ],
                        $lineup['startXI'] ?? []
                    ),
                    'substitutes' => array_map(
                        static fn (array $player): array => [
                            'id' => isset($player['player']['id']) ? (int) $player['player']['id'] : null,
                            'name' => $player['player']['name'] ?? null,
                            'number' => $player['player']['number'] ?? null,
                            'position' => $player['player']['pos'] ?? null,
                        ],
                        $lineup['substitutes'] ?? []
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
                    'time' => $event['time'] ?? null,
                    'team' => [
                        'id' => isset($event['team']['id']) ? (int) $event['team']['id'] : null,
                        'name' => $event['team']['name'] ?? null,
                    ],
                    'player' => [
                        'id' => isset($event['player']['id']) ? (int) $event['player']['id'] : null,
                        'name' => $event['player']['name'] ?? null,
                    ],
                    'assist' => [
                        'id' => isset($event['assist']['id']) ? (int) $event['assist']['id'] : null,
                        'name' => $event['assist']['name'] ?? null,
                    ],
                    'type' => $event['type'] ?? null,
                    'detail' => $event['detail'] ?? null,
                    'comments' => $event['comments'] ?? null,
                ];
            },
            $eventsPayload
        );
    }

    private function cacheKey(string $key): string
    {
        return "apifootball:" . $key;
    }

    private function normalizePercentage(mixed $value): ?float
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

    private function normalizeInteger(mixed $value): ?int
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
