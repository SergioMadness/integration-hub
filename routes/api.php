<?php

use App\Http\Controllers\BillingController;
use App\Http\Controllers\WorkflowRunController;
use Illuminate\Support\Facades\Route;

$callbacks = function (): void {
    Route::post('workflows/{id}/run', [WorkflowRunController::class, 'webhook'])
        ->whereUuid('id')->middleware('throttle:60,1')->name('flows.webhook');
    Route::post('billing/paycloud', [BillingController::class, 'callback'])->middleware('throttle:120,1')->name('billing.callback');
};

Route::domain('{hubSite}')->group($callbacks);
// Existing senders may address this installation directly by IP or another host.
Route::name('direct.')->group($callbacks);
