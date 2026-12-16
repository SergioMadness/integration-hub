<?php

declare(strict_types=1);

namespace professionalweb\IntegrationHub\Metrics;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class Recorder
{
    public static function safely(Closure $write): void
    {
        if (! config('metrics.enabled', true)) {
            return;
        }
        try {
            // A savepoint keeps PostgreSQL usable when the host is inside a transaction.
            DB::transactionLevel() ? DB::transaction($write) : $write();
        } catch (Throwable $e) {
            Log::warning('Monitoring write failed', ['exception_type' => $e::class]);
        }
    }

    public static function call(string $source, string $status, array $attributes = []): void
    {
        self::safely(fn () => DB::table('metric_events')->insert([
            'id' => (string) Str::uuid(), 'kind' => 'call', 'source' => $source, 'status' => $status,
            'occurred_at' => now(), 'finished_at' => now(),
        ] + $attributes));
    }

    public static function enqueue(string $id, string $operation, string $service, array $context): void
    {
        self::safely(fn () => DB::table('metric_events')->insertOrIgnore([
            'id' => $id, 'kind' => 'module', 'status' => 'queued', 'occurred_at' => now(),
            'queued_at' => now()->format('Y-m-d H:i:s.v'), 'operation' => $operation, 'service' => $service,
            'module' => config('metrics.modules')[$operation] ?? 'other',
        ] + $context));
    }

    public static function start(string $id): void
    {
        self::safely(function () use ($id): void {
            $query = DB::table('metric_events')->where('id', $id)->where('status', 'queued');
            if ($queued = $query->value('queued_at')) {
                $now = now();
                $query->update(['status' => 'running', 'started_at' => $now->format('Y-m-d H:i:s.v'),
                    'wait_ms' => max(0, (int) Carbon::parse($queued)->diffInMilliseconds($now))]);
            }
        });
    }

    public static function deliveryFailed(string $id, string $reason): void
    {
        self::safely(function () use ($id, $reason): void {
            $row = DB::table('metric_events')->where('id', $id)->whereNull('finished_at')->first(['started_at', 'queued_at']);
            if (! $row) {
                return;
            }
            $elapsed = max(0, (int) Carbon::parse($row->started_at ?? $row->queued_at)->diffInMilliseconds(now()));
            if ($row->started_at) {
                self::finish($id, $reason, ['duration_ms' => $elapsed]);
            } else {
                self::finish($id, $reason === 'queue_timeout' ? 'queue_timeout' : 'not_started', ['wait_ms' => $elapsed]);
            }
        });
    }

    public static function finish(string $id, ?string $error, array $measurements = []): void
    {
        self::safely(fn () => DB::table('metric_events')->where('id', $id)->whereNull('finished_at')->update([
            'status' => $error ? 'failed' : 'success', 'error_code' => $error,
            'finished_at' => now()->format('Y-m-d H:i:s.v'),
        ] + $measurements));
    }
}
