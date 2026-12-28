<?php

use App\Http\Controllers\Api\SiteController;
use Illuminate\Support\Facades\Route;

// API-only backend: the SPA is served separately (frontend slice).
// Root returns a small JSON pointer instead of the Laravel welcome page.
Route::get('/', fn () => response()->json([
    'name' => 'Porikkhar Hall API',
    'health' => url('/api/health'),
    'site' => url('/api/site'),
]));

Route::get('/sitemap.xml', [SiteController::class, 'sitemap'])->name('sitemap');
Route::get('/robots.txt', [SiteController::class, 'robots'])->name('robots');
