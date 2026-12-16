<?php

use App\Billing\BillingOrder;
use App\Billing\Subscriptions;
use App\Jobs\RunScheduledWorkflow;
use App\Models\User;
use App\Workflows\ConveyorDeliveries;
use App\Workflows\EscalationWorkflow;
use App\Workflows\Monitoring;
use App\Workflows\WorkflowDefinitions;
use App\Workflows\WorkflowSchedule;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;
use professionalweb\IntegrationHub\Metrics\Rollups;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('deployment:catalog {path}', function (WorkflowDefinitions $definitions): void {
    $operations = $definitions->selectedOperations($definitions->installedOperations());
    $path = $this->argument('path');
    File::ensureDirectoryExists(dirname($path));
    File::replace($path, json_encode((object) $operations, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n", 0644);
})->purpose('Сохранить схемы установленных операций для редактора');

Artisan::command('billing:reconcile', function (Subscriptions $subscriptions) {
    BillingOrder::where('status', 'creating')->whereNull('provider_id')->where('created_at', '<', now()->subMinutes(10))
        ->update(['status' => 'unconfirmed']);
    $orders = BillingOrder::whereIn('status', ['pending', 'creating', 'unconfirmed'])->whereNotNull('provider_id')
        ->orderByRaw('case when checked_at is null then 0 else 1 end')->orderBy('checked_at')->oldest()->limit(25)->get();
    $failed = 0;
    foreach ($orders as $order) {
        $order->forceFill(['checked_at' => now()])->save();
        try {
            $subscriptions->reconcile($order);
        } catch (DomainException $exception) {
            $this->warn($order->id.' — '.$exception->getMessage());
            $failed++;
        }
    }

    return $failed ? 1 : 0;
})->purpose('Сверить ожидающие платежи с PayCloud');

Artisan::command('workflow:run-due', function (): int {
    $minute = CarbonImmutable::now('UTC')->startOfMinute();
    $flows = WorkflowSchedule::pending($minute)->select(['id', 'published_version', 'schedule_cron', 'schedule_timezone']);
    $failed = 0;
    foreach ($flows->lazyById() as $flow) {
        try {
            if ((new CronExpression($flow->schedule_cron))->isDue($minute, $flow->schedule_timezone)) {
                RunScheduledWorkflow::dispatch($flow->id, $flow->published_version, $minute);
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->error("Не удалось обработать расписание процесса {$flow->id}.");
            $failed++;
        }
    }

    return $failed ? 1 : 0;
})->purpose('Запустить процессы, назначенные на текущую минуту');

if (! config('deployment.enabled') || config('deployment.application') === config('deployment.hub')) {
    if (config('metrics.enabled')) {
        Schedule::command('metrics:sample')->everyMinute()->runInBackground()->onOneServer()->withoutOverlapping(5);
        Schedule::command('metrics:aggregate')->everyFiveMinutes()->runInBackground()->onOneServer()->withoutOverlapping(60);
        Schedule::command('metrics:prune')->dailyAt('03:17')->runInBackground()->onOneServer()->withoutOverlapping(60);
    }
    Schedule::command('workflow:run-due')->everyMinute()->withoutOverlapping(5);
}

Artisan::command('metrics:sample {--dry-run}', function (Monitoring $monitoring): int {
    $alerts = $monitoring->sample();
    foreach ($alerts as $alert) {
        $this->warn($alert);
    }
    if (! $this->option('dry-run') && ! $monitoring->notify($alerts)) {
        $this->error('Не удалось доставить оповещения в Telegram.');

        return 1;
    }

    return 0;
})->purpose('Снять показатели очереди и проверить пороги оповещения');

Artisan::command('metrics:aggregate', function (Rollups $rollups): void {
    $this->info('Учтено записей — '.$rollups->aggregate());
})->purpose('Обновить почасовую и суточную статистику');

Artisan::command('metrics:prune', function (Rollups $rollups): void {
    $rollups->prune();
})->purpose('Удалить устаревшие данные мониторинга');

Schedule::command('billing:reconcile')->everyFiveMinutes()->withoutOverlapping(20);

if (config('deployment.enabled') && config('deployment.application') === config('deployment.hub')) {
    Schedule::call(fn () => app(ConveyorDeliveries::class)->expire())->name('ihub:expire-conveyor-steps')->everyMinute();
}

Artisan::command('workflow:install-escalation {owner : UUID владельца} {--bindings= : JSON с подключениями и путями API} {--publish : Опубликовать и активировать процесс}', function (
    EscalationWorkflow $escalation,
): int {
    $owner = User::where('uuid', $this->argument('owner'))->firstOrFail();
    $publish = (bool) $this->option('publish');
    $bindings = $this->option('bindings') ? File::json($this->option('bindings'), JSON_THROW_ON_ERROR) : [];
    $flow = $escalation->install($owner, $bindings, $publish);
    $this->info(($flow->is_active ? 'Опубликованный процесс' : 'Черновик процесса')." — {$flow->id}");

    return 0;
})->purpose('Установить в личном кабинете процесс эскалации. Пример настроек: resources/workflows/jira-escalation.bindings.example.json');
