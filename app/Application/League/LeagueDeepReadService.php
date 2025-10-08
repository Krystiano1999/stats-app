<?php

declare(strict_types=1);

namespace App\Application\League;

use App\Application\Club\ClubDeepReadService;
use App\Infrastructure\ApiFootball\ApiClient;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use function array_map;
use function now;
use function sprintf;

final class LeagueDeepReadService
{
    private const CACHE_PREFIX = 'apifootball:';

    public function __construct(
        private readonly ApiClient $apiClient,
        private readonly ClubDeepReadService $clubDeepReadService,
        private readonly CacheRepository $cache
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function fetch(int $leagueId = 140, int $season = 2025, string $leagueName = 'La Liga'): array
    {
        return $this->cache->remember(
            $this->cacheKey(sprintf('league:%d:%d', $leagueId, $season)),
            now()->addDay(),
            function () use ($leagueId, $season, $leagueName): array {
                /** @var array<int, array<string, mixed>> $teams */
                $teams = $this->apiClient->get('/teams', [
                    'league' => $leagueId,
                    'season' => $season,
                ]);

                return [
                    'league' => [
                        'id' => $leagueId,
                        'name' => $leagueName,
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

    private function cacheKey(string $suffix): string
    {
        return self::CACHE_PREFIX . $suffix;
    }
}
