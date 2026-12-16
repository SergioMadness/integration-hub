<?php

use App\Http\Controllers\Api\ProcessOptionController;
use App\Http\Controllers\Api\SubsystemController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\ConnectionController;
use App\Http\Controllers\ConnectionOAuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FlowController;
use App\Http\Controllers\FlowDiagramController;
use App\Http\Controllers\IntegrationAccessController;
use App\Http\Controllers\MetricsController;
use App\Http\Controllers\TariffController;
use App\Http\Controllers\WorkflowImportController;
use App\Http\Controllers\WorkflowRunController;
use App\Http\Controllers\WorkflowTemplateController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login']);

    Route::get('/register', [RegisterController::class, 'showRegistrationForm'])->name('register');
    Route::post('/register', [RegisterController::class, 'register']);

    Route::get('/auth/{provider}/redirect', [SocialAuthController::class, 'redirect'])->name('social.redirect');
    Route::get('/auth/{provider}/callback', [SocialAuthController::class, 'callback'])->name('social.callback');
});

Route::middleware('auth')->group(function () {
    Route::get('/', DashboardController::class)->name('home');
    Route::get('admin/metrics', [MetricsController::class, 'index'])->middleware('can:view-system-metrics')->name('metrics.index');
    Route::get('/dashboard', fn (Request $request) => to_route('home', $request->query()));
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

    Route::post('flows/escalation', [FlowController::class, 'escalation'])->name('flows.escalation');
    Route::get('flows/import', [WorkflowImportController::class, 'create'])->name('flows.import');
    Route::post('flows/import', [WorkflowImportController::class, 'store'])->name('flows.import.store');
    Route::resource('flows', FlowController::class)->except('show')->whereUuid('flow');
    Route::post('flows/diagram', [FlowDiagramController::class, 'store'])->name('flows.diagram.store');
    Route::get('flows/{id}/diagram', [FlowDiagramController::class, 'show'])->whereUuid('id')->name('flows.diagram.show');
    Route::put('flows/{id}/diagram', [FlowDiagramController::class, 'update'])->whereUuid('id')->name('flows.diagram.update');
    Route::prefix('admin')->middleware('can:manage-workflow-templates')->group(function () {
        Route::get('templates/catalog', [WorkflowTemplateController::class, 'catalog'])->name('templates.catalog');
        Route::resource('templates', WorkflowTemplateController::class)->only(['index', 'edit', 'update']);
    });
    Route::get('flows/{id}/versions', [FlowController::class, 'versions'])->whereUuid('id')->name('flows.versions');
    Route::post('flows/{id}/versions/{version}/restore', [FlowController::class, 'restore'])
        ->whereUuid('id')->whereNumber('version')->name('flows.versions.restore');
    Route::resource('connections', ConnectionController::class)->except('show')->whereUuid('connection');
    Route::prefix('connections/{connection}/oauth')->whereUuid('connection')
        ->middleware('throttle:30,1')->name('connections.oauth.')->group(function () {
            Route::post('authorize', [ConnectionOAuthController::class, 'authorizeConnection'])->block()->name('authorize');
            Route::get('callback', [ConnectionOAuthController::class, 'callback'])->block(30, 15)->name('callback');
        });
    Route::get('billing', [BillingController::class, 'index'])->name('billing.index');
    Route::post('billing/tariffs/{tariff}', [BillingController::class, 'purchase'])->whereUuid('tariff')->name('billing.purchase');
    Route::post('billing/orders/{order}/refresh', [BillingController::class, 'refresh'])->whereUuid('order')->name('billing.refresh');
    Route::prefix('admin/integration-access')->middleware('can:manage-integration-access')->name('integration-access.')->group(function () {
        Route::get('/', [IntegrationAccessController::class, 'index'])->name('index');
        Route::patch('{owner}', [IntegrationAccessController::class, 'update'])->whereUuid('owner')->name('update');
    });
    Route::prefix('admin')->middleware('can:manage-tariffs')->group(function () {
        Route::post('billing/orders/{order}/recover', [BillingController::class, 'recover'])->whereUuid('order')->name('billing.recover');
        Route::resource('tariffs', TariffController::class)->except(['show', 'destroy'])->whereUuid('tariff');
        Route::patch('tariffs/{tariff}/publication', [TariffController::class, 'publication'])
            ->whereUuid('tariff')->name('tariffs.publication');
    });
    Route::post('api/connections/{connection}/tools', [ConnectionController::class, 'tools'])
        ->whereUuid('connection')->name('api.connections.tools');
    Route::get('api/connections/{connection}/pipelines', [ConnectionController::class, 'pipelines'])
        ->whereUuid('connection')->middleware('throttle:60,1')->name('api.connections.pipelines');
    Route::get('flows/{id}/conversation', [WorkflowRunController::class, 'conversation'])->whereUuid('id')->name('flows.conversation');
    Route::post('flows/{id}/conversation', [WorkflowRunController::class, 'message'])->whereUuid('id')->name('flows.message');
    Route::post('flows/preview', [WorkflowRunController::class, 'preview'])->name('flows.preview');
    Route::post('flows/schedule/preview', [FlowController::class, 'previewSchedule'])->name('flows.schedule.preview');
    Route::post('flows/{id}/run', [WorkflowRunController::class, 'store'])->whereUuid('id')->name('flows.run');
    Route::match(['post', 'delete'], 'flows/{id}/webhook-token', [WorkflowRunController::class, 'token'])->whereUuid('id')->name('flows.webhook-token');
    Route::get('flows/{id}/runs', [WorkflowRunController::class, 'index'])->whereUuid('id')->name('flows.runs');
    Route::get('flows/{id}/node-statistics', [WorkflowRunController::class, 'nodeStatistics'])->whereUuid('id')->name('flows.node-statistics');

    // JSON API for the flow editor
    Route::prefix('api')->name('api.')->group(function () {
        Route::get('subsystems', [SubsystemController::class, 'index'])->name('subsystems.index');
        Route::apiResource('process-options', ProcessOptionController::class)->only(['index', 'store', 'update', 'destroy']);
    });
});
