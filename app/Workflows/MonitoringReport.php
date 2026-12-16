<?php

namespace App\Workflows;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\Metrics\Rollups;

final class MonitoringReport
{
    private const EMPTY = ['call' => 0, 'accepted' => 0, 'duplicate' => 0, 'rejected' => 0, 'process' => 0,
        'external' => 0, 'success' => 0, 'failed' => 0, 'process_ms' => 0, 'module' => 0, 'done' => 0,
        'unstarted' => 0, 'errors' => 0, 'duration' => 0, 'wait' => 0, 'api' => 0, 'tokens' => 0, 'cost' => null, 'retries' => 0,
        'running' => 0, 'queued' => 0, 'p95' => null];

    public function __construct(private readonly Rollups $rollups, private readonly Monitoring $monitoring, private readonly WorkflowDefinitions $definitions) {}

    public function build(CarbonImmutable $from, CarbonImmutable $until, array $filters): array
    {
        $hours = (int) $from->diffInHours($until);
        $hourly = $hours <= 48 && $from->greaterThanOrEqualTo(now()->startOfDay()->subDays(config('metrics.hourly_days')));
        $grain = $hourly ? 'hour' : 'day';
        $format = $hourly ? 'Y-m-d H' : 'Y-m-d';
        $start = $from->subHours($hours);
        // Read individual events only in the two hours bisected by rolling 24-hour boundaries.
        $partialHours = $hourly && ! $from->isStartOfHour() ? [$start->startOfHour(), $from->startOfHour()] : [];
        $boundary = $from->toDateTimeString();
        $tab = $filters['tab'] ?? 'modules';
        $criteria = Arr::only($filters, ['owner_id', 'flow_id', 'source']);
        $task = Arr::only($filters, ['module', 'operation', 'error_code']);
        $current = $previous = self::EMPTY;
        $timeline = $groups = $histograms = $sources = $incidents = $modules = $operations = [];
        for ($at = $from->startOfHour(); $at < $until; $at = $hourly ? $at->addHour() : $at->addDay()) {
            $timeline[$at->format($format)] = self::EMPTY;
        }

        foreach ($this->rollups->series($start, $until, $grain, $criteria, $partialHours)->cursor() as $row) {
            $isModule = $row->kind === 'module';
            $bucket = substr($row->bucket, 0, $hourly ? 13 : 10);
            if ($isModule) {
                $modules[$row->module] = true;
                if (! isset($task['module']) || $row->module === $task['module']) {
                    $operations[$row->operation] = true;
                }
                if (array_diff_assoc($task, (array) $row)) {
                    continue;
                }
            }
            if ($row->bucket < $boundary || ! isset($timeline[$bucket])) {
                $this->count($previous, $row);

                continue;
            }

            $this->count($current, $row);
            $this->count($timeline[$bucket], $row);
            if (! $isModule) {
                $sources[$row->source] ??= self::EMPTY;
                $this->count($sources[$row->source], $row);
            }
            if ($row->status === 'failed' || $row->status === 'rejected') {
                $code = $row->error_code ?? 'http_'.$row->http_code;
                $key = $row->kind.'|'.($row->operation ?? $row->source).'|'.$code;
                $incidents[$key] ??= ['kind' => $row->kind, 'module' => $row->module, 'operation' => $row->operation,
                    'source' => $row->source, 'code' => $code, 'qty' => 0, 'owners' => []];
                $incidents[$key]['qty'] += $row->quantity;
                if ($row->owner_id) {
                    $incidents[$key]['owners'][$row->owner_id] = true;
                }
            }

            $keys = ['clients' => $row->owner_id, 'flows' => $row->flow_id];
            if ($isModule) {
                $keys += ['modules' => $row->module, 'operations' => $row->operation];
            }
            foreach (array_filter($keys) as $type => $key) {
                $groups[$type][$key] ??= self::EMPTY + ['owner_id' => $row->owner_id];
                $this->count($groups[$type][$key], $row);
                if ($isModule && ! in_array($row->error_code, ['queue_timeout', 'not_started'], true) && in_array($type, ['modules', 'operations'], true) && in_array($row->status, ['success', 'failed'], true)) {
                    foreach (Rollups::histogram($row) as $ms => $n) {
                        $histograms[$type][$key][$ms] = ($histograms[$type][$key][$ms] ?? 0) + $n;
                    }
                }
            }
        }

        foreach ($histograms as $type => $items) {
            foreach ($items as $key => $histogram) {
                ksort($histogram, SORT_NUMERIC);
                $needed = (int) ceil(array_sum($histogram) * .95);
                foreach ($histogram as $ms => $qty) {
                    $needed -= $qty;
                    if ($needed <= 0) {
                        $groups[$type][$key]['p95'] = $ms;
                        break;
                    }
                }
            }
        }

        foreach (['modules', 'operations', 'clients', 'flows'] as $type) {
            $groups[$type] = collect($groups[$type] ?? [])->filter(fn ($row) => ! $task || $row['module'])
                ->sortByDesc(fn ($row) => [$row['module'], $row['process']]);
        }
        try {
            $catalog = $this->definitions->catalog();
        } catch (\Throwable $error) {
            report($error);
            $catalog = [];
        }
        $moduleLabels = $operationLabels = [];
        foreach ($catalog as $operation => $metadata) {
            $module = config('metrics.modules')[$operation] ?? null;
            if ($module) {
                $moduleLabels[$module] = $metadata['module']['name'] ?? $module;
                $operationLabels[$operation] = $metadata['name'] ?? $operation;
            }
        }
        $incidents = collect($incidents)->sortByDesc('qty');
        $clients = DB::table('users')->orderBy('name')->pluck('name', 'uuid');
        $flows = DB::table('flow')->when($filters['owner_id'] ?? null, fn ($q, $owner) => $q->where('owner_id', $owner))
            ->orderBy('name')->pluck('name', 'id');
        $plans = $this->monitoring->plans();
        $active = $this->monitoring->active($criteria);
        $services = $this->monitoring->services();
        $samples = DB::table('metric_samples')->where('minute', '>=', $from)->where('minute', '<', $until)
            ->selectRaw('substr(cast(minute as text), 1, '.($hourly ? 13 : 10).') as bucket, max(waiting) as waiting, max(oldest_seconds) as age')
            ->groupBy('bucket')->get()->keyBy('bucket');
        $history = $tab === 'history' ? DB::table('metric_events')->where('kind', 'module')->where($criteria + $task)
            ->where('occurred_at', '>=', $from)->where('occurred_at', '<', $until)->latest('occurred_at')->orderBy('id')
            ->simplePaginate(40)->appends($filters) : null;

        return compact('current', 'previous', 'timeline', 'groups', 'sources', 'clients', 'flows', 'modules', 'operations',
            'moduleLabels', 'operationLabels', 'incidents', 'plans', 'active', 'services', 'samples', 'history', 'tab', 'hourly');
    }

    private function count(array &$totals, object $row): void
    {
        $qty = (int) $row->quantity;
        $totals[$row->kind] += $qty;
        if ($row->kind === 'call') {
            if (isset($totals[$row->status])) {
                $totals[$row->status] += $qty;
            }
        } elseif ($row->kind === 'process') {
            if (in_array($row->source, ['webhook', 'events', 'operator', 'mcp'], true)) {
                $totals['external'] += $qty;
            }
            if ($row->status !== 'running') {
                $totals[$row->status] += $qty;
                $totals['process_ms'] += $row->duration_ms;
            }
        } else {
            if (in_array($row->status, ['queued', 'running'], true)) {
                $totals[$row->status] += $qty;

                return;
            }
            if (in_array($row->error_code, ['queue_timeout', 'not_started'], true)) {
                $totals['unstarted'] += $qty;

                return;
            }
            $totals['done'] += $qty;
            $totals['errors'] += $row->status === 'failed' ? $qty : 0;
            $totals['duration'] += $row->duration_ms;
            $totals['wait'] += $row->wait_ms;
            $totals['api'] += $row->api_calls;
            $totals['tokens'] += $row->tokens;
            $totals['retries'] += $row->retries;
            if ($row->cost_micros !== null) {
                $totals['cost'] += $row->cost_micros;
            }
        }
    }
}
