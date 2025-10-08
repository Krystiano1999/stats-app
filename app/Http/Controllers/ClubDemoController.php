<?php

namespace App\Http\Controllers;

use App\Application\Club\ClubDeepReadService;
use Illuminate\Http\JsonResponse;

final class ClubDemoController extends Controller
{
    public function __construct(private readonly ClubDeepReadService $svc) {}

    public function realMadrid(): JsonResponse
    {
        $league = (int) env('LALIGA_LEAGUE_ID', 140);
        $season = (int) env('LALIGA_SEASON', 2025);

        $data = $this->svc->getRealMadridDeep($league, $season);

        return response()->json($data);
    }
}
