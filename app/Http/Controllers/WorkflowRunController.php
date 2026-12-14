<?php

namespace App\Http\Controllers;

use App\Billing\UsageMeter;
use App\Workflows\WebhookDelivery;
use App\Workflows\WorkflowDefinitions;
use App\Workflows\WorkflowPublications;
use App\Workflows\WorkflowRunner;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkflowRunController extends Controller
{
    public function __construct(private readonly WorkflowDefinitions $definitions, private readonly WorkflowRunner $runner) {}

    public function preview(Request $request): JsonResponse|StreamedResponse
    {
        $data = $request->validate([
            'nodes' => ['required', 'array', 'max:200'],
            'input' => ['present', 'array'],
            'samples' => ['sometimes', 'array'],
            'samples.*' => ['array'],
            'stream' => ['sometimes', 'boolean'],
        ]);

        $owner = $request->user()->uuid;
        $graph = $this->definitions->graph($data['nodes'], $owner, allowUnbound: true);
        $this->definitions->validateLinks($graph, $owner);
        $run = function (?Closure $onStep = null) use ($graph, $data, $owner): array {
            $meter = UsageMeter::begin($owner, 'preview');
            try {
                $result = $this->runner->run($graph, $data['input'], true, $data['samples'] ?? [], false, $meter, onStep: $onStep);

                return $result;
            } finally {
                $meter->finish($result['status'] ?? 'failed');
            }
        };
        if (! ($data['stream'] ?? false)) {
            return response()->json($run());
        }

        return response()->stream(function () use ($run): void {
            $previous = ignore_user_abort(true);
            try {
                $emit = static function (array $event): void {
                    echo json_encode($event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE)."\n";
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                };
                $result = $run($emit);
                $emit(['type' => 'complete', 'status' => $result['status']]);
            } finally {
                ignore_user_abort((bool) $previous);
            }
        }, 200, ['Content-Type' => 'application/x-ndjson', 'Cache-Control' => 'private, no-store', 'X-Accel-Buffering' => 'no']);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['input' => ['present', 'array']]);

        $flows = Flow::where('owner_id', $request->user()->uuid)->whereKey($id);

        return response()->json($this->runner->runSaved($flows, $data['input'], 'manual'));
    }

    public function conversation(Request $request, string $id): View
    {
        $flow = Flow::where('owner_id', $request->user()->uuid)->where('is_active', true)->findOrFail($id);
        abort_unless(data_get($flow->data, 'start._ui.operator_chat'), 404);

        return view('flows.conversation', compact('flow'));
    }

    public function message(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'chat_id' => ['required', 'string', 'max:1024'], 'query' => ['required', 'string', 'max:32000'],
            'player_id' => ['required', 'string', 'max:1024'], 'wl_slug' => ['required', 'string', 'max:1024'],
            'operator_email' => ['required', 'email'], 'transcript' => ['nullable', 'string', 'max:200000'],
            ...array_fill_keys(['operator_name', 'chat_group', 'channel', 'chat_link', 'token'], ['nullable', 'string', 'max:1024']),
        ]);
        $flows = Flow::where('owner_id', $request->user()->uuid)->whereKey($id);
        $flow = (clone $flows)->firstOrFail();
        abort_unless(data_get($flow->data, 'start._ui.operator_chat'), 404);
        $delivery = new WebhookDelivery((string) $request->header('Idempotency-Key'), $request->getContent());
        $result = $this->runner->runSaved($flows, $data, 'operator', $delivery);

        return $this->deliveryResponse($result);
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
                foreach ($run->steps as &$step) {
                    if (isset($step['audit'])) {
                        $step['audit'] = Crypt::decrypt($step['audit']);
                    }
                }
                unset($step);
                $run->created_at = Carbon::parse($run->created_at)->toISOString();

                return $run;
            });

        return response()->json($runs);
    }

    public function nodeStatistics(Request $request, string $id, WorkflowPublications $publications): JsonResponse
    {
        $flow = Flow::where('owner_id', $request->user()->uuid)->findOrFail($id, ['id', 'data', 'draft_definition', 'published_version']);
        $data = $request->validate([
            'timezone' => ['sometimes', 'string', 'timezone:all_with_bc'],
            'version' => ['sometimes', 'integer', 'min:1'],
        ]);
        $nodeIds = $publications->editorNodeIds($flow, isset($data['version']) ? (int) $data['version'] : null);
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
        foreach ($nodeIds as $nodeId) {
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

        return $this->deliveryResponse($result);
    }

    private function deliveryResponse(array $result): JsonResponse
    {
        if ($result['status'] === 'running') {
            return response()->json($result, 202)->header('Retry-After', '2');
        }
        $failed = $result['status'] === 'failed';
        $body = $failed ? ['step' => Arr::only(Arr::last($result['steps']), ['id', 'error'])] : ['output' => $result['output']];

        return response()->json(Arr::only($result, ['run_id', 'status']) + $body, $failed ? 422 : 200);
    }
}
