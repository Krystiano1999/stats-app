<?php

declare(strict_types=1);

namespace App\Application\League;

use App\Application\Club\ClubDeepReadService;
use App\Infrastructure\ApiFootball\ApiClient;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use function array_map;
use function now;

final class LeagueDeepReadService
{
    private const CACHE_TTL_DAYS = 1;

    public function __construct(
        private readonly ApiClient $apiClient,
        private readonly ClubDeepReadService $clubDeepReadService,
        private readonly CacheRepository $cache
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function fetch(int $leagueId = 140, int $season = 2025): array
    {
        return $this->cache->remember(
            $this->cacheKey("league:{$leagueId}:{$season}"),
            now()->addDays(self::CACHE_TTL_DAYS),
            function () use ($leagueId, $season): array {
                /** @var array<int, array<string, mixed>> $teams */
                $teams = $this->apiClient->get('/teams', [
                    'league' => $leagueId,
                    'season' => $season,
                ]);

                return [
                    'league' => [
                        'id' => $leagueId,
                        'name' => 'La Liga',
                        'season' => $season,
                    ],
                    'teams' => array_map(
                        fn (array $teamPayload): array => $this->clubDeepReadService->buildTeamAggregate(
                            $teamPayload,
                            $leagueId,
                            $season
                        ),
                        $teams
                    ),
                ];
            }
        );
    }

    private function cacheKey(string $key): string
    {
        return "apifootball:" . $key;
    }
}
