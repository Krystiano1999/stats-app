<?php

use App\Http\Controllers\LeagueDemoController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/demo/laliga', LeagueDemoController::class);
