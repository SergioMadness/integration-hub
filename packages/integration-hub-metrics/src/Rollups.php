<?php

declare(strict_types=1);

namespace professionalweb\IntegrationHub\Metrics;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class Rollups
{
    private const DIMENSIONS = ['kind', 'source', 'status', 'owner_id', 'flow_id', 'module', 'operation', 'service', 'error_code', 'http_code'];

    private const TOTALS = ['duration_ms', 'wait_ms', 'api_calls', 'tokens', 'cost_micros', 'quantity', 'retries'];

    private function raw(string $table, array $partialHours = []): Builder
    {
        if ($table === 'metric_events') {
            return DB::table($table)->where(fn (Builder $q) => $this->unrolled($q, 'metrics_rolled_at', 'occurred_at', $partialHours))
                ->select([...self::DIMENSIONS, 'duration_ms', 'wait_ms', 'api_calls', 'tokens', 'cost_micros'])
                ->selectRaw('1 as quantity, case when attempt > 1 then 1 else 0 end as retries, occurred_at as bucket');
        }

        $elapsed = DB::getDriverName() === 'pgsql'
            ? 'CAST(EXTRACT(EPOCH FROM (r.updated_at - r.created_at))*1000 AS bigint)'
            : "(strftime('%s', r.updated_at) - strftime('%s', r.created_at))*1000";

        return DB::table('workflow_runs as r')->join('flow as f', 'r.flow_id', '=', 'f.id')
            ->where(fn (Builder $q) => $this->unrolled($q, 'r.metrics_rolled_at', 'r.created_at', $partialHours))
            ->selectRaw("'process' as kind, r.source, r.status, f.owner_id, r.flow_id, null as module, null as operation,
                null as service, case when r.status = 'failed' then 'workflow' end as error_code, null as http_code,
                coalesce(r.duration_ms, $elapsed, 0) as duration_ms, 0 as wait_ms, 0 as api_calls, 0 as tokens, null as cost_micros,
                1 as quantity, 0 as retries, r.created_at as bucket");
    }

    private function unrolled(Builder $query, string $marker, string $time, array $partialHours): void
    {
        $query->whereNull($marker);
        foreach ($partialHours as $hour) {
            $query->orWhere(fn (Builder $q) => $q->where($time, '>=', $hour)->where($time, '<', $hour->addHour()));
        }
    }

    /** One SQL snapshot prevents double counting while a batch commits. */
    public function series(CarbonImmutable $from, CarbonImmutable $until, string $grain, array $filters, array $partialHours = []): Builder
    {
        $stored = DB::table('metric_rollups')->where('grain', $grain)->whereNotIn('bucket', $partialHours)
            ->where('bucket', '>=', $from)->where('bucket', '<', $until)
            ->select([...self::DIMENSIONS, ...self::TOTALS, 'bucket'])->selectRaw('cast(histogram as text) as histogram');

        foreach (['metric_events' => 'occurred_at', 'workflow_runs' => 'r.created_at'] as $table => $time) {
            $stored->unionAll($this->raw($table, $partialHours)->where($time, '>=', $from)->where($time, '<', $until)
                ->selectRaw('null as histogram'));
        }

        return DB::query()->fromSub($stored, 'facts')->where(array_intersect_key($filters, array_flip(['owner_id', 'flow_id', 'source'])));
    }

    public function aggregate(): int
    {
        return Cache::lock('metrics:aggregate', 3600)->get(function (): int {
            $count = 0;
            foreach (['workflow_runs', 'metric_events'] as $table) {
                $runs = $table === 'workflow_runs';
                $id = $runs ? 'r.id' : 'id';
                $query = $this->raw($table)->addSelect($id)
                    ->when($runs, fn (Builder $q) => $q->whereIn('r.status', ['success', 'failed']),
                        fn (Builder $q) => $q->whereNotNull('finished_at'))
                    ->orderBy($runs ? 'r.created_at' : 'occurred_at')->orderBy($id)->limit(1000)
                    ->lock($runs && DB::getDriverName() === 'pgsql' ? 'for update of r' : true);

                do {
                    $size = DB::transaction(function () use ($query, $table): int {
                        $rows = $query->get();
                        if ($rows->isEmpty()) {
                            return 0;
                        }
                        $groups = [];
                        foreach ($rows as $row) {
                            $fields = array_intersect_key((array) $row, array_flip(self::DIMENSIONS));
                            foreach (['hour' => 13, 'day' => 10] as $grain => $length) {
                                $bucket = substr($row->bucket, 0, $length).($grain === 'day' ? ' 00:00:00' : ':00:00');
                                $key = hash('sha256', json_encode([$fields, $grain, $bucket], JSON_THROW_ON_ERROR));
                                $groups[$key] ??= ['id' => $key, 'grain' => $grain, 'bucket' => $bucket] + $fields
                                    + array_fill_keys(self::TOTALS, null) + ['histogram' => []];
                                self::add($groups[$key], $row);
                            }
                        }
                        foreach (array_chunk($groups, 250, true) as $batch) {
                            $prior = DB::table('metric_rollups')->whereIn('id', array_keys($batch))->lockForUpdate()->get()->keyBy('id');
                            foreach ($batch as $key => &$group) {
                                if (isset($prior[$key])) {
                                    self::add($group, $prior[$key]);
                                }
                                $group['histogram'] = json_encode($group['histogram'], JSON_THROW_ON_ERROR);
                            }
                            unset($group);
                            DB::table('metric_rollups')->upsert(array_values($batch), ['id'], [...self::TOTALS, 'histogram']);
                        }
                        DB::table($table)->whereIn('id', $rows->pluck('id'))->update(['metrics_rolled_at' => now()]);

                        return $rows->count();
                    }, 3);
                    $count += $size;
                } while ($size === 1000);
            }

            return $count;
        }) ?: 0;
    }

    private static function add(array &$group, object $row): void
    {
        foreach (self::TOTALS as $field) {
            if ($row->$field !== null) {
                $group[$field] += (int) $row->$field;
            }
        }
        foreach (self::histogram($row) as $ms => $count) {
            $group['histogram'][$ms] = ($group['histogram'][$ms] ?? 0) + $count;
        }
    }

    /** Bound the histogram size by keeping two significant decimal digits, rounded upwards. */
    public static function histogram(object $row): array
    {
        if (isset($row->histogram)) {
            return json_decode($row->histogram, true, flags: JSON_THROW_ON_ERROR);
        }
        $ms = max(0, (int) $row->duration_ms);
        $step = 10 ** max(0, strlen((string) $ms) - 2);

        return [(int) (ceil($ms / $step) * $step) => 1];
    }

    public function prune(): void
    {
        $detail = config('metrics.detail_days');
        $hour = config('metrics.hourly_days');
        $day = config('metrics.daily_days');
        if ($detail < 1 || $hour < $detail || $day < $hour) {
            throw new InvalidArgumentException('Проверьте сроки хранения метрик. Нужно 1 ≤ детализация ≤ часы ≤ дни.');
        }
        $today = now()->startOfDay();
        DB::table('metric_events')->whereNotNull('metrics_rolled_at')->where('occurred_at', '<', $today->copy()->subDays($detail))->delete();
        DB::table('metric_samples')->where('minute', '<', $today->copy()->subDays($detail))->delete();
        DB::table('metric_workers')->where('seen_at', '<', $today->copy()->subDay())->delete();
        foreach (['hour' => $hour, 'day' => $day] as $grain => $days) {
            DB::table('metric_rollups')->where('grain', $grain)->where('bucket', '<', $today->copy()->subDays($days))->delete();
        }
    }
}
