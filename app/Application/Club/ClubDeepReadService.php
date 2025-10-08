<?php

namespace App\Application\Club;

use App\Infrastructure\Services\ApiFootball\ApiClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final class ClubDeepReadService
{
    public function __construct(private readonly ApiClient $api) {}

    public static function make(): self
    {
        return new self(ApiClient::make());
    }

    /**
     * @return array<string,mixed>
     */
    public function getRealMadridDeep(int $leagueId, int $season): array
    {
        $team = $this->findTeamByName('Real Madrid', $leagueId, $season);
        if (!$team) {
            return ['team' => null, 'recent' => [], 'upcoming' => []];
        }

        $teamId = (int) ($team['team']['id'] ?? 0);

        $recent = $this->fixturesByTeam($teamId, $season, ['FT','AET','PEN'])
            ->sortByDesc(fn ($fx) => $fx['fixture']['date'])
            ->take(5)
            ->values()
            ->all();

        $upcoming = $this->fixturesByTeam($teamId, $season, ['NS','TBD'])
            ->sortBy(fn ($fx) => $fx['fixture']['date'])
            ->take(5)
            ->values()
            ->all();

        $recentDetails = [];
        foreach ($recent as $fx) {
            $fid = (int) $fx['fixture']['id'];
            $recentDetails[] = [
                'fixture'     => $this->slimFixture($fx),
                'lineups'     => $this->fixtureLineups($fid),
                'players'     => $this->fixturePlayers($fid),
                'team_stats'  => $this->fixtureTeamStats($fid),
                'events'      => $this->fixtureEvents($fid),
            ];
        }

        $upcomingSlim = array_map(fn ($fx) => $this->slimFixture($fx), $upcoming);

        return [
            'team'     => [
                'id'     => $team['team']['id'] ?? null,
                'name'   => $team['team']['name'] ?? null,
                'logo'   => $team['team']['logo'] ?? null,
                'venue'  => $team['venue']['name'] ?? null,
                'city'   => $team['venue']['city'] ?? null,
            ],
            'recent'   => $recentDetails,
            'upcoming' => $upcomingSlim,
        ];
    }

    /** @return array<string,mixed>|null */
    private function findTeamByName(string $name, int $leagueId, int $season): ?array
    {
        $keyName = str_replace(' ', '_', strtolower($name));

        return Cache::remember("team.$leagueId.$season.$keyName", 600, function () use ($name, $leagueId, $season) {
            $res = $this->api->get('teams', [
                'search' => $name,   
                'league' => $leagueId,
                'season' => $season,
            ]);

            return collect($res)->firstWhere('team.name', $name);
        });
    }

    /** @return \Illuminate\Support\Collection<int, array<string,mixed>> */
    private function fixturesByTeam(int $teamId, int $season, array $statusIn): Collection
    {
        $cacheKey = "fixtures.$teamId.$season.".implode('-', $statusIn);

        return Cache::remember($cacheKey, 300, function () use ($teamId, $season, $statusIn) {
            $res = $this->api->get('fixtures', [
                'team'   => $teamId,
                'season' => $season,
            ]);
            return collect($res)->filter(function ($fx) use ($statusIn) {
                $st = $fx['fixture']['status']['short'] ?? '';
                return in_array($st, $statusIn, true);
            });
        });
    }

    /** @param array<string,mixed> $fx @return array<string,mixed> */
    private function slimFixture(array $fx): array
    {
        return [
            'id'      => $fx['fixture']['id'],
            'utc'     => $fx['fixture']['date'],
            'status'  => $fx['fixture']['status']['short'] ?? 'NS',
            'round'   => $fx['league']['round'] ?? null,
            'home'    => [
                'id'   => $fx['teams']['home']['id'],
                'name' => $fx['teams']['home']['name'],
                'logo' => $fx['teams']['home']['logo'] ?? null,
                'goals'=> $fx['goals']['home'] ?? null,
            ],
            'away'    => [
                'id'   => $fx['teams']['away']['id'],
                'name' => $fx['teams']['away']['name'],
                'logo' => $fx['teams']['away']['logo'] ?? null,
                'goals'=> $fx['goals']['away'] ?? null,
            ],
            'league'  => [
                'id'   => $fx['league']['id'],
                'name' => $fx['league']['name'],
                'season' => $fx['league']['season'],
            ],
        ];
    }

    /** @return array<int, array<string,mixed>> */
    private function fixtureLineups(int $fixtureId): array
    {
        return Cache::remember("fx.$fixtureId.lineups", 300, function () use ($fixtureId) {
            $res = $this->api->get('fixtures/lineups', ['fixture' => $fixtureId]);

            return array_map(function ($teamBlock) {
                return [
                    'team'      => $teamBlock['team'],
                    'coach'     => $teamBlock['coach'] ?? null,
                    'formation' => $teamBlock['formation'] ?? null,
                    'startXI'   => array_map(fn ($p) => $p['player'], $teamBlock['startXI'] ?? []),
                    'subs'      => array_map(fn ($p) => $p['player'], $teamBlock['substitutes'] ?? []),
                ];
            }, $res);
        });
    }

    /** @return array<int, array<string,mixed>> */
    private function fixturePlayers(int $fixtureId): array
    {
        return Cache::remember("fx.$fixtureId.players", 300, function () use ($fixtureId) {
            $res = $this->api->get('fixtures/players', ['fixture' => $fixtureId]);

            return array_map(function ($teamBlock) {
                return [
                    'team'    => $teamBlock['team'],
                    'players' => array_map(function ($row) {
                        $stats = $row['statistics'][0] ?? [];
                        return [
                            'player'          => $row['player'],
                            'minutes'         => $stats['games']['minutes'] ?? null,
                            'shots_total'     => $stats['shots']['total'] ?? null,
                            'shots_on'        => $stats['shots']['on'] ?? null,
                            'fouls_committed' => $stats['fouls']['committed'] ?? null,
                            'fouls_drawn'     => $stats['fouls']['drawn'] ?? null,
                            'cards_yellow'    => $stats['cards']['yellow'] ?? null,
                            'cards_red'       => $stats['cards']['red'] ?? null,
                            'goals'           => $stats['goals']['total'] ?? null,
                            'assists'         => $stats['goals']['assists'] ?? null,
                            'key_passes'      => $stats['passes']['key'] ?? null,
                        ];
                    }, $teamBlock['players'] ?? []),
                ];
            }, $res);
        });
    }

    /** @return array<int, array<string,mixed>> */
    private function fixtureTeamStats(int $fixtureId): array
    {
        return Cache::remember("fx.$fixtureId.teamstats", 300, function () use ($fixtureId) {
            $res = $this->api->get('fixtures/statistics', ['fixture' => $fixtureId]);

            return array_map(function ($row) {
                $stats = collect($row['statistics'] ?? [])->keyBy('type');
                return [
                    'team'        => $row['team'],
                    'possession'  => self::percentToInt($stats->get('Ball Possession')['value'] ?? null),
                    'shots_total' => (int) ($stats->get('Total Shots')['value'] ?? 0),
                    'shots_on'    => (int) ($stats->get('Shots on Goal')['value'] ?? 0),
                    'fouls'       => (int) ($stats->get('Fouls')['value'] ?? 0),
                    'corners_for' => (int) ($stats->get('Corner Kicks')['value'] ?? 0),
                    'offsides'    => (int) ($stats->get('Offsides')['value'] ?? 0),
                ];
            }, $res);
        });
    }

    /** @return array<int, array<string,mixed>> */
    private function fixtureEvents(int $fixtureId): array
    {
        return Cache::remember("fx.$fixtureId.events", 300, function () use ($fixtureId) {
            $res = $this->api->get('fixtures/events', ['fixture' => $fixtureId]);

            return array_map(function ($e) {
                return [
                    'time'     => $e['time'] ?? null,
                    'team'     => $e['team'] ?? null,
                    'player'   => $e['player'] ?? null,
                    'assist'   => $e['assist'] ?? null,
                    'type'     => $e['type'] ?? null,
                    'detail'   => $e['detail'] ?? null,
                    'comments' => $e['comments'] ?? null,
                ];
            }, $res);
        });
    }

    private static function percentToInt(?string $v): ?int
    {
        if ($v === null) {
            return null;
        }
        return (int) str_replace('%', '', $v);
    }
}
