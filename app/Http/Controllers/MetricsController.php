<?php

namespace App\Http\Controllers;

use App\Workflows\Monitoring;
use App\Workflows\MonitoringReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MetricsController extends Controller
{
    public function index(Request $request, MonitoringReport $report): Response
    {
        $filters = array_filter($request->validate([
            'period' => ['sometimes', 'in:today,24h,7d,30d,custom'],
            'from' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
            'owner_id' => ['nullable', 'uuid'], 'flow_id' => ['nullable', 'uuid'],
            'module' => ['nullable', 'string', 'max:100'], 'operation' => ['nullable', 'string', 'max:120'],
            'source' => ['nullable', 'in:manual,webhook,workflow,schedule,operator,mcp,events'],
            'tab' => ['sometimes', 'in:modules,clients,flows,errors,services,history'],
            'error_code' => ['nullable', 'string', 'max:48'],
        ]));
        $now = CarbonImmutable::now();
        $today = $now->startOfDay();
        $period = $filters['period'] ?? '24h';
        [$from, $until] = match ($period) {
            'today' => [$today, $now->startOfHour()->addHour()],
            '7d' => [$today->subDays(6), $today->addDay()],
            '30d' => [$today->subDays(29), $today->addDay()],
            'custom' => [CarbonImmutable::parse($filters['from']), CarbonImmutable::parse($filters['to'])->addDay()],
            default => [$now->startOfSecond()->subDay(), $now->startOfSecond()->addSecond()],
        };
        if ($from < $today->subDays(config('metrics.daily_days'))) {
            return redirect()->route('metrics.index')->withErrors(['from' => 'Период выходит за срок хранения статистики.']);
        }

        return response()->view($request->ajax() ? 'metrics-summary' : 'metrics', compact('filters', 'from', 'until', 'period', 'now') + $report->build($from, $until, $filters))
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')->header('Vary', 'X-Requested-With');
    }

    public function scrape(Request $request, Monitoring $monitoring): Response
    {
        $token = config('metrics.scrape_token');
        abort_unless(config('metrics.enabled') && ($request->server('IHUB_INTERNAL_METRICS') === '1'
            || (filled($token) && hash_equals($token, (string) $request->bearerToken()))), 404);

        return response($monitoring->prometheus(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8', 'Cache-Control' => 'no-store',
        ]);
    }
}
