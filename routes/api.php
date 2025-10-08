<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ClubDemoController;

Route::get('/demo/real-madrid', [ClubDemoController::class, 'realMadrid']);
