<?php

use App\Http\Controllers\MetricsController;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::get('/metrics', [MetricsController::class, 'scrape'])->name('metrics.scrape');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $workflowPayload = fn (Request $request): bool => $request->isJson() && $request->is('flows/preview', 'flows/*/run', 'api/workflows/*/run');
        $middleware->trimStrings(except: [$workflowPayload, 'client_secret']);
        $middleware->convertEmptyStringsToNull(except: [$workflowPayload]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['client_secret']);
    })->create();
