<?php

use App\Billing\Tariff;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

Route::domain('cp.{hubSite}')->group(__DIR__.'/panel.php');

Route::domain('{hubSite}')->group(function (): void {
    Route::get('/', fn (): View => view('landing', [
        'tariffs' => Tariff::forSale()->get(['name', 'price_minor', 'days', 'run_limit', 'step_limit']),
    ]))->name('landing');

    // Keep bookmarked pages and already registered OAuth callbacks working.
    Route::get('{path}', function (Request $request, string $path) {
        $panel = rtrim(route('home'), '/');
        $query = $request->getQueryString();

        return redirect()->away($panel.($path === 'dashboard' ? '' : '/'.$path).($query ? '?'.$query : ''))
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    })->where('path', '(?:dashboard|login|register|flows|connections|billing|admin|auth)(?:/.*)?');
});

Route::redirect('/', config('app.url'));
