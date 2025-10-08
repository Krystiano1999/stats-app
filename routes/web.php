<?php

use Illuminate\Support\Facades\Route;
use App\Infrastructure\Services\ApiFootball\ApiClient;
use App\Application\Club\ClubDeepReadService;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/test-football', function () {
    $client = ApiClient::make();
    return $client->get('status');
});

Route::get('/test-real', function () {
    $svc = ClubDeepReadService::make();
    return $svc->getRealMadridDeep(140, 2025);
});