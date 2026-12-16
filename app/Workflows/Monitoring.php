<?php

namespace App\Workflows;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use professionalweb\IntegrationHub\Metrics\Recorder;
use Throwable;

final class Monitoring
{
    private int $heartbeatAt = 0;

    public function heartbeat(): void
    {
        if (time() - $this->heartbeatAt < 20) {
            return;
        }
        $this->heartbeatAt = time();
        Recorder::safely(function (): void {
            $cpu = function_exists('getrusage') ? getrusage() : [];
            $seconds = 0;
            foreach (['ru_utime.', 'ru_stime.'] as $prefix) {
                $seconds += ($cpu[$prefix.'tv_sec'] ?? 0) + ($cpu[$prefix.'tv_usec'] ?? 0) / 1000000;
            }
            DB::table('metric_workers')->upsert([[
                'id' => hash('sha256', gethostname().':'.getmypid()), 'service' => config('deployment.application'),
                'seen_at' => now(), 'memory_bytes' => memory_get_usage(true), 'cpu_seconds' => $seconds,
            ]], ['id']);
        });
    }

    public function workers(): Collection
    {
        return DB::table('metric_workers')->where('seen_at', '>=', now()->subSeconds(220))->get();
    }

    public function services(): Collection
    {
        $names = collect(config('deployment.operations'))->push(config('deployment.hub'))->unique();
        $workers = $this->workers()->countBy('service');
        $activity = DB::table('metric_events')->where('kind', 'module')
            ->where(fn ($q) => $q->whereNull('finished_at')->orWhere('finished_at', '>=', now()->subMinute()))
            ->select('service')->selectRaw("COUNT(CASE WHEN status = 'queued' THEN 1 END) AS waiting,
                COUNT(CASE WHEN status = 'running' THEN 1 END) AS running,
                COUNT(finished_at) AS throughput, MIN(CASE WHEN status = 'queued' THEN occurred_at END) AS oldest")
            ->groupBy('service')->get()->keyBy('service');

        return $names->merge($activity->keys())->merge($workers->keys())->unique()->mapWithKeys(function (string $name) use ($workers, $activity): array {
            $stats = $activity->get($name);

            return [$name => [
                'workers' => $workers->get($name, 0), 'running' => $stats->running ?? 0,
                'waiting' => $stats->waiting ?? 0, 'throughput' => $stats->throughput ?? 0,
                'oldest' => isset($stats->oldest) ? (int) Carbon::parse($stats->oldest)->diffInSeconds(now()) : 0,
            ]];
        });
    }

    public function active(array $filters = []): array
    {
        $before = now()->subSeconds(config('metrics.stuck_seconds'));
        $flows = DB::table('workflow_runs as r')->join('flow as f', 'f.id', '=', 'r.flow_id')->where('r.status', 'running');
        $events = DB::table('metric_events')->where('kind', 'process')->where('status', 'running');
        foreach (['owner_id' => 'f.owner_id', 'flow_id' => 'r.flow_id', 'source' => 'r.source'] as $key => $field) {
            if (isset($filters[$key])) {
                $flows->where($field, $filters[$key]);
                $events->where($key, $filters[$key]);
            }
        }
        $active = $flows->select('r.created_at as started')->unionAll($events->select('occurred_at as started'));

        return (array) DB::query()->fromSub($active, 'active_runs')
            ->selectRaw('count(*) as active, count(case when started < ? then 1 end) as stuck', [$before])->first();
    }

    public function plans(): Collection
    {
        return DB::table('billing_orders')->where('status', 'paid')->where('starts_at', '<=', now())->where('ends_at', '>', now())
            ->get(['owner_id', 'name', 'runs_used', 'steps_used', 'run_limit', 'step_limit'])->keyBy('owner_id');
    }

    /** Persist only numeric samples. Notification text contains no payloads or exception messages. */
    public function sample(): array
    {
        $services = $this->services();
        $alerts = [];
        foreach ($services as $service => $values) {
            if (! $values['workers'] && (config('deployment.enabled') || $values['waiting'])) {
                $alerts["service.$service"] = "Нет сигнала от воркеров сервиса $service";
            }
        }
        $minute = now()->startOfMinute();
        DB::table('metric_samples')->upsert([[
            'minute' => $minute, 'waiting' => $services->sum('waiting'), 'running' => $services->sum('running'),
            'oldest_seconds' => $services->max('oldest') ?? 0,
        ]], ['minute']);
        $history = DB::table('metric_samples')->where('minute', '>=', $minute->copy()->subMinutes(5))
            ->orderBy('minute')->pluck('waiting');
        if ($history->count() === 6 && $history->sliding(2)->every(fn ($pair) => $pair->first() < $pair->last())) {
            $alerts['queue'] = 'Очередь заданий растёт пять минут подряд';
        }
        if ($stuck = $this->active()['stuck']) {
            $alerts['stuck'] = "Превышено время выполнения процессов ($stuck)";
        }
        $errors = DB::table('metric_events')->where('kind', 'module')->where('finished_at', '>=', now()->subMinutes(10))
            ->groupBy('module')->select('module')->selectRaw("count(*) as total, count(case when status = 'failed' then 1 end) as errors")->get();
        foreach ($errors as $row) {
            if ($row->total >= config('metrics.min_samples') && 100 * $row->errors / $row->total > config('metrics.error_percent')) {
                $alerts["module.$row->module"] = "Модуль $row->module за 10 минут вернул $row->errors ошибок на $row->total заданий";
            }
        }
        foreach ($this->plans() as $id => $plan) {
            if (100 * max($plan->runs_used / max(1, $plan->run_limit), $plan->steps_used / max(1, $plan->step_limit)) >= config('metrics.limit_percent')) {
                $alerts["plan.$id"] = "Клиент $id достиг порога расхода тарифа";
            }
        }

        return $alerts;
    }

    public function notify(array $alerts): bool
    {
        $token = config('metrics.bot_token');
        $chat = config('metrics.chat_id');
        if (! $token || ! $chat) {
            return true;
        }
        $ok = true;
        foreach ($alerts as $key => $message) {
            $cache = 'metrics:alert:'.$key;
            if (! Cache::add($cache, true, config('metrics.cooldown'))) {
                continue;
            }
            try {
                $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(6)
                    ->post("https://api.telegram.org/bot{$token}/sendMessage", ['chat_id' => $chat, 'text' => "Integration Hub\n".$message]);
                if ($response->successful() && $response->json('ok') === true) {
                    continue;
                }
            } catch (Throwable) {
                // Telegram embeds the bot credential in the URL. Do not log client exceptions.
            }
            Cache::forget($cache);
            $ok = false;
        }

        return $ok;
    }

    public function prometheus(): string
    {
        $lines = [];
        $emit = static function (string $metric, int|float $value, array $labels = []) use (&$lines): void {
            $pairs = [];
            foreach ($labels as $key => $label) {
                $pairs[] = $key.'="'.addcslashes($label, "\\\"\n").'"';
            }
            $lines[] = 'ihub_'.$metric.($pairs ? '{'.implode(',', $pairs).'}' : '').' '.$value;
        };
        $emit('stuck', $this->active()['stuck']);
        foreach ($this->services() as $service => $stats) {
            foreach ($stats as $key => $value) {
                $emit($key, $value, ['service' => $service]);
            }
        }
        foreach ($this->workers()->groupBy('service') as $service => $workers) {
            $emit('worker_memory_bytes', $workers->sum('memory_bytes'), ['service' => $service]);
            foreach ($workers as $worker) {
                $emit('worker_cpu_seconds_total', $worker->cpu_seconds, ['service' => $service, 'worker' => substr($worker->id, 0, 12)]);
            }
        }
        $from = now()->subMinutes(5);
        $activity = DB::table('metric_events')->select('kind', 'status')->where('occurred_at', '>=', $from)
            ->unionAll(DB::table('workflow_runs')->where('created_at', '>=', $from)->selectRaw("'process' as kind, status"));
        foreach (DB::query()->fromSub($activity, 'recent')->groupBy('kind', 'status')->selectRaw('kind, status, count(*) as qty')->get() as $row) {
            $emit('activity_5m', $row->qty, ['kind' => $row->kind, 'status' => $row->status]);
        }
        $rows = DB::table('metric_events')->where('kind', 'module')->where('finished_at', '>=', $from)
            ->groupBy('module', 'status')->selectRaw('module, status, count(*) as qty, sum(duration_ms) as ms')->get();
        foreach ($rows->groupBy('module') as $module => $group) {
            $emit('duration_ms_5m', $group->sum('ms') / $group->sum('qty'), ['module' => $module]);
            foreach ($group as $row) {
                $emit('executions_5m', $row->qty, ['module' => $module, 'status' => $row->status]);
            }
        }
        if (DB::getDriverName() === 'pgsql') {
            $emit('postgres_connections', DB::table('pg_stat_activity')->whereRaw('datname = current_database()')->count());
            $emit('component_up', 1, ['component' => 'postgres']);
        }
        if (config('cache.default') === 'redis') {
            try {
                $info = Redis::connection('cache')->info('memory');
                $emit('redis_memory_bytes', $info['Memory']['used_memory'] ?? $info['used_memory'] ?? 0);
                $emit('component_up', 1, ['component' => 'redis']);
            } catch (Throwable) {
                $emit('component_up', 0, ['component' => 'redis']);
            }
        }

        return implode("\n", $lines)."\n";
    }
}
