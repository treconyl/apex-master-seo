<?php

use Treconyl\ApexMasterSeo\Http\Controllers\AuthController;
use Treconyl\ApexMasterSeo\Http\Controllers\CategoryController;
use Treconyl\ApexMasterSeo\Http\Controllers\ContentController;
use Treconyl\ApexMasterSeo\Http\Controllers\McpController;
use Treconyl\ApexMasterSeo\Http\Controllers\MediaController;
use Treconyl\ApexMasterSeo\Http\Controllers\MediaManageController;
use Treconyl\ApexMasterSeo\Http\Controllers\PostController;
use Treconyl\ApexMasterSeo\Http\Controllers\PreviewController;
use Treconyl\ApexMasterSeo\Http\Controllers\SettingController;
use Treconyl\ApexMasterSeo\Http\Controllers\TokenController;
use Treconyl\ApexMasterSeo\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/seo')->name('apexseo.')->middleware('api')->group(function () {
    Route::get('connector', [AuthController::class, 'connector'])->middleware('throttle:apexseo-connector')->name('connector');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:apexseo-login')->name('login');

    Route::middleware(['auth:sanctum', 'throttle:apexseo-api'])->group(function () {
        // Auth & session
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('ping', [AuthController::class, 'ping'])->name('ping');
        Route::get('me', [AuthController::class, 'me'])->name('me');

        // Scoped token for the app's cloud publisher (create + publish posts only)
        Route::post('tokens/cloud', [TokenController::class, 'store'])->name('tokens.cloud.store');
        Route::delete('tokens/cloud', [TokenController::class, 'destroy'])->name('tokens.cloud.destroy');

        // Posts
        Route::get('posts', [PostController::class, 'index'])->name('posts.index');
        Route::post('posts', [PostController::class, 'store'])->name('posts.store');
        Route::get('posts/{id}', [PostController::class, 'show'])->name('posts.show');
        Route::patch('posts/{id}', [PostController::class, 'update'])->name('posts.update');
        Route::post('posts/{id}/publish', [PostController::class, 'publish'])->name('posts.publish');
        Route::post('posts/{id}/unpublish', [PostController::class, 'unpublish'])->name('posts.unpublish');
        Route::delete('posts/{id}', [PostController::class, 'destroy'])->name('posts.destroy');

        // Other content models (products, pages…) from `apexseo.content`
        Route::get('content', [ContentController::class, 'types'])->name('content.types');
        Route::get('content/{type}', [ContentController::class, 'index'])->name('content.index');
        Route::post('content/{type}', [ContentController::class, 'store'])->name('content.store');
        Route::get('content/{type}/{id}', [ContentController::class, 'show'])->name('content.show');
        Route::patch('content/{type}/{id}', [ContentController::class, 'update'])->name('content.update');

        // Media & draft preview
        Route::get('media', [MediaController::class, 'index'])->name('media.index');
        Route::post('media', [MediaController::class, 'store'])->middleware('throttle:apexseo-upload')->name('media.store');
        Route::middleware('throttle:apexseo-media-write')->group(function () {
            Route::post('media/folders', [MediaManageController::class, 'folder'])->name('media.folder');
            Route::patch('media', [MediaManageController::class, 'rename'])->name('media.rename');
            Route::post('media/move', [MediaManageController::class, 'move'])->name('media.move');
            Route::post('media/copy', [MediaManageController::class, 'copy'])->name('media.copy');
            Route::post('media/delete', [MediaManageController::class, 'destroy'])->name('media.destroy');
        });
        Route::post('preview', [PreviewController::class, 'store'])->middleware('throttle:apexseo-upload')->name('preview.store');

        // Categories
        Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::patch('categories/{id}', [CategoryController::class, 'update'])->name('categories.update');
        Route::delete('categories/{id}', [CategoryController::class, 'destroy'])->name('categories.destroy');

        // Users & roles
        Route::get('roles', [UserController::class, 'roles'])->name('roles.index');
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::patch('users/{id}', [UserController::class, 'update'])->name('users.update');
        Route::post('users/{id}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');

        // Settings & SEO health
        Route::get('settings', [SettingController::class, 'index'])->name('settings.index');
        Route::patch('settings', [SettingController::class, 'update'])->name('settings.update');
        Route::get('health', [SettingController::class, 'health'])->name('health');
    });

    // Streamable HTTP MCP (JSON-RPC 2.0)
    Route::post('mcp', [McpController::class, 'handle'])
        ->middleware(['auth:sanctum', 'throttle:apexseo-mcp'])
        ->name('mcp');
});

// Signed, expiring, noindex draft preview rendered by the host's own theme.
Route::get('seo-preview/{id}', [PreviewController::class, 'show'])
    ->middleware(['web', 'signed'])
    ->where('id', '[A-Za-z0-9]{40}')
    ->name('apexseo.preview');
