<?php

use Illuminate\Support\Facades\Route;

Route::get('plugin/admin-menu-links/menu-links.js', function () {
    return response()->file(dirname(__DIR__) . '/resources/assets/admin-menu-links.js', [
        'Content-Type' => 'application/javascript; charset=UTF-8',
        'X-Content-Type-Options' => 'nosniff',
        'Cache-Control' => 'no-cache',
    ]);
});
