<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $input = $request->validate(['timezone' => ['sometimes', 'string', 'timezone:all_with_bc']]);
        $zone = $input['timezone'] ?? config('app.timezone');
        $now = Carbon::now($zone);
        $day = $now->copy()->startOfDay();
        $from = $day->copy()->setTimezone(config('app.timezone'));
        $until = $day->copy()->addDay()->startOfDay()->setTimezone(config('app.timezone'));
        $owner = $request->user()->uuid;

        $perFlow = DB::table('workflow_runs')->whereColumn('flow_id', 'flow.id');
        $latest = (clone $perFlow)->latest('created_at')->orderByDesc('id')->limit(1);
        $flows = Flow::where('owner_id', $owner)->select(['id', 'name', 'is_active'])
            ->selectSub((clone $perFlow)->where('created_at', '>=', $from)->where('created_at', '<', $until)->selectRaw('COUNT(*)'), 'started_today')
            ->selectSub((clone $perFlow)->where('status', 'failed')->selectRaw('COUNT(*)'), 'failed_total')
            ->selectSub((clone $latest)->select('created_at'), 'last_started_at')
            ->selectSub($latest->select('status'), 'last_status')
            ->withCasts(['last_started_at' => 'datetime'])
            ->orderByDesc('updated_at')->orderBy('id')->limit(10)->get();

        $data = compact('flows', 'zone', 'now');
        if ($flows->isNotEmpty()) {
            $runs = DB::table('workflow_runs as r')->join('flow as f', 'f.id', '=', 'r.flow_id')
                ->where('f.owner_id', $owner)->whereNull('f.deleted_at');
            $data['totals'] = (clone $runs)->selectRaw('COUNT(*) AS total')
                ->selectRaw("COUNT(CASE WHEN r.status = 'running' THEN 1 END) AS active")
                ->selectRaw('COUNT(CASE WHEN r.created_at >= ? AND r.created_at < ? THEN 1 END) AS started', [$from, $until])
                ->selectRaw("COUNT(CASE WHEN r.status = 'failed' AND r.updated_at >= ? AND r.updated_at < ? THEN 1 END) AS failed", [$from, $until])
                ->selectRaw("COUNT(CASE WHEN r.status = 'failed' THEN 1 END) AS failed_total")
                ->first();

            $failures = (clone $runs)->where('r.status', 'failed')->latest('r.updated_at')->orderByDesc('r.id')
                ->limit(100)->get(['r.flow_id', 'f.name', 'r.steps', 'r.updated_at']);
            $data['recentErrors'] = $this->groupErrors($failures);
            $data['busyNodes'] = (clone $runs)->join('workflow_node_visits as v', 'v.run_id', '=', 'r.id')
                ->where('r.status', 'running')->whereNull('v.finished_at')
                ->groupBy('r.flow_id', 'f.name', 'v.node_id')
                ->select('r.flow_id', 'f.name', 'v.node_id')
                ->selectRaw('COUNT(*) AS active, MIN(v.started_at) AS oldest')
                ->orderBy('oldest')->orderBy('r.flow_id')->orderBy('v.node_id')->get();
        }

        return response()->view($request->ajax() ? 'dashboard-summary' : 'home', $data)
            ->header('Cache-Control', 'private, no-store')->header('Vary', 'X-Requested-With');
    }

    private function groupErrors(Collection $failures): Collection
    {
        $groups = [];
        foreach ($failures as $failure) {
            $steps = json_decode($failure->steps, true, flags: JSON_THROW_ON_ERROR);
            $step = $steps ? $steps[array_key_last($steps)] : [];
            $node = $step['id'] ?? null;
            $message = $step['error'] ?? 'Причина ошибки не записана.';
            $key = json_encode([$failure->flow_id, $node, $message], JSON_THROW_ON_ERROR);
            $groups[$key] ??= [
                'name' => $failure->name, 'flow_id' => $failure->flow_id, 'node' => $node, 'message' => $message,
                'last_at' => Carbon::parse($failure->updated_at), 'count' => 0,
            ];
            $groups[$key]['count']++;
        }

        return collect(array_values($groups));
    }
}
