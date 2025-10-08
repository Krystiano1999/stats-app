<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\League\LeagueDeepReadService;
use Illuminate\Http\JsonResponse;

final class LeagueDemoController extends Controller
{
    public function __construct(private readonly LeagueDeepReadService $leagueDeepReadService)
    {
    }

    public function __invoke(): JsonResponse
    {
        $payload = $this->leagueDeepReadService->fetch();

        return response()->json($payload);
    }
}
