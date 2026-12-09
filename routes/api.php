<?php

use ApexSeo\Connector\ConnectorController as C;
use Illuminate\Support\Facades\Route;

Route::prefix('api/seo')->middleware('api')->group(function () {
    Route::get('connector', [C::class, 'connector']);
    Route::post('login', [C::class, 'login'])->middleware('throttle:apexseo-login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [C::class, 'logout']);
        Route::get('ping', [C::class, 'ping']);
        Route::post('posts', [C::class, 'store']);
        Route::post('posts/{id}/publish', [C::class, 'publish']);
    });
});
