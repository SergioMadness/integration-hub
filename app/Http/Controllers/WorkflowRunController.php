<?php

namespace App\Http\Controllers;

use App\Billing\UsageMeter;
use App\Workflows\WebhookDelivery;
use App\Workflows\WorkflowDefinitions;
use App\Workflows\WorkflowPublications;
use App\Workflows\WorkflowRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use Symfony\Component\HttpFoundation\Response;

class WorkflowRunController extends Controller
{
    public function __construct(private readonly WorkflowDefinitions $definitions, private readonly WorkflowRunner $runner) {}

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nodes' => ['required', 'array', 'max:200'],
            'input' => ['present', 'array'],
            'samples' => ['sometimes', 'array'],
            'samples.*' => ['array'],
        ]);

        $graph = $this->definitions->graph($data['nodes'], $request->user()->uuid);
        $this->definitions->validateLinks($graph, $request->user()->uuid);
        $meter = UsageMeter::begin($request->user()->uuid, 'preview');
        $result = $this->runner->run($graph, $data['input'], true, $data['samples'] ?? [], false, $meter);
        $meter->finish($result['status']);

        return response()->json($result);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['input' => ['present', 'array']]);

        $flows = Flow::where('owner_id', $request->user()->uuid)->whereKey($id);

        return response()->json($this->runner->runSaved($flows, $data['input'], 'manual'));
    }

    public function token(Request $request, string $id): JsonResponse
    {
        $flow = Flow::where('owner_id', $request->user()->uuid)->findOrFail($id);
        $token = $request->isMethod('delete') ? null : Str::random(64);
        $flow->webhook_token_hash = $token ? hash('sha256', $token) : null;
        $flow->save();

        return response()->json(['token' => $token])->header('Cache-Control', 'no-store');
    }

    public function index(Request $request, string $id): JsonResponse
    {
        $flow = Flow::where('owner_id', $request->user()->uuid)->findOrFail($id);
        $runs = DB::table('workflow_runs')->where('flow_id', $flow->id)->latest()->limit(20)
            ->get(['id', 'source', 'status', 'steps', 'created_at', 'flow_version'])
            ->map(function (object $run): object {
                $run->steps = json_decode($run->steps, true);
                $run->created_at = Carbon::parse($run->created_at)->toISOString();

                return $run;
            });

        return response()->json($runs);
    }

    public function nodeStatistics(Request $request, string $id, WorkflowPublications $publications): JsonResponse
    {
        $flow = Flow::where('owner_id', $request->user()->uuid)->findOrFail($id, ['id', 'data', 'draft_definition']);
        $data = $request->validate(['timezone' => ['sometimes', 'string', 'timezone:all_with_bc']]);
        $today = Carbon::now($data['timezone'] ?? config('app.timezone'))->startOfDay();
        $from = $today->copy()->setTimezone(config('app.timezone'));
        $until = $today->copy()->addDay()->startOfDay()->setTimezone(config('app.timezone'));

        $counts = DB::table('workflow_node_visits as visits')->join('workflow_runs as runs', 'runs.id', '=', 'visits.run_id')
            ->where('runs.flow_id', $flow->id)->groupBy('visits.node_id')
            ->select('visits.node_id')
            ->selectRaw("COUNT(CASE WHEN visits.finished_at IS NULL AND runs.status = 'running' THEN 1 END) AS active")
            ->selectRaw('COUNT(CASE WHEN visits.started_at >= ? AND visits.started_at < ? THEN 1 END) AS today', [$from, $until])
            ->selectRaw('COUNT(*) AS total')
            ->get()->keyBy('node_id');
        $failures = DB::table('workflow_runs')->where('flow_id', $flow->id)->where('status', 'failed')
            ->whereNotNull('failed_node_id')->groupBy('failed_node_id')
            ->select('failed_node_id')->selectRaw('COUNT(*) AS errors')->pluck('errors', 'failed_node_id');

        $nodes = [];
        $visible = $flow->draft_definition !== null ? $publications->editing($flow)['nodes'] : ($flow->data ?? []);
        foreach (array_keys($visible) as $nodeId) {
            $count = $counts->get($nodeId);
            $nodes[$nodeId] = [
                'active' => (int) ($count->active ?? 0),
                'today' => (int) ($count->today ?? 0),
                'total' => (int) ($count->total ?? 0),
                'errors' => (int) $failures->get($nodeId, 0),
            ];
        }

        return response()->json((object) $nodes)->header('Cache-Control', 'private, no-store');
    }

    public function webhook(Request $request, string $id): JsonResponse
    {
        abort_unless($request->bearerToken(), Response::HTTP_UNAUTHORIZED);
        $raw = $request->getContent();
        abort_if(strlen($raw) > 1048576, Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        abort_unless($request->isJson() && str_starts_with(ltrim($raw), '{') && json_validate($raw), 422, 'Передайте объект JSON.');

        $flows = Flow::whereKey($id)->where('webhook_token_hash', hash('sha256', $request->bearerToken()));
        $key = $request->header('Idempotency-Key');
        $delivery = $key === null ? null : new WebhookDelivery($key, $raw);
        $result = $this->runner->runSaved($flows, json_decode($raw, true), 'webhook', $delivery);
        if ($result['status'] === 'running') {
            return response()->json($result, 202)->header('Retry-After', '2');
        }
        $failed = $result['status'] === 'failed';
        $body = $failed ? ['step' => Arr::only(Arr::last($result['steps']), ['id', 'error'])] : ['output' => $result['output']];

        return response()->json(Arr::only($result, ['run_id', 'status']) + $body, $failed ? 422 : 200);
    }
}
