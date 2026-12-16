<?php

namespace App\Http\Controllers;

use App\Models\WorkflowTemplate;
use App\Workflows\EscalationWorkflow;
use App\Workflows\WorkflowPublications;
use App\Workflows\WorkflowSchedule;
use Cron\CronExpression;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\View\View;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;

class FlowController extends Controller
{
    public function __construct(private readonly WorkflowPublications $publications) {}

    public function index(Request $request): View
    {
        $flows = Flow::where('owner_id', $request->user()->uuid)->latest()->paginate(20);

        return view('flows.index', compact('flows'));
    }

    public function escalation(Request $request, EscalationWorkflow $escalation): RedirectResponse
    {
        abort_unless(in_array($request->user()->uuid, config('workflows.integration_operators'), true), 403);
        $flow = $escalation->install($request->user(), [], false);

        return to_route('flows.edit', $flow->id);
    }

    public function create(Request $request): View
    {
        $id = $request->query('template');
        abort_if($id !== null && ! is_string($id), 404);
        $selectedTemplate = filled($id) ? WorkflowTemplate::findOrFail($id) : null;
        $editing = $selectedTemplate?->only('name', 'is_active', 'is_default');
        $initial = $selectedTemplate?->nodes;
        if (! $selectedTemplate && $request->query('iteration') === 'jira') {
            $editing = ['name' => 'Вложения Jira'];
            $initial = File::json(resource_path('workflows/jira-attachment.json'), JSON_THROW_ON_ERROR);
        } elseif (! $selectedTemplate) {
            $start = ['x' => 48, 'y' => 84];
            if ($request->boolean('iteration')) {
                $start['inputTemplate'] = json_encode(['item' => '', 'index' => 0]);
            }
            $initial = ['start' => ['id' => 'start', 'subsystem' => 'start', 'next' => [], 'prev' => [], '_ui' => $start]];
        }

        return view('flows.create', [
            'templates' => WorkflowTemplate::orderBy('name')->get(['id', 'name', 'description']),
            'selectedTemplate' => $selectedTemplate,
            'editing' => $editing,
            'initial' => $initial,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $flow = new Flow;
        $flow->owner_id = $request->user()->uuid;

        return $this->save($request, $flow);
    }

    public function edit(Request $request, string $id): View
    {
        $flow = Flow::where('owner_id', $request->user()->uuid)->findOrFail($id);

        $sourceVersion = null;
        if ($request->has('version')) {
            $sourceVersion = filter_var($request->query('version'), FILTER_VALIDATE_INT);
            abort_if($sourceVersion === false, 404);
        }
        $editing = $this->publications->editing($flow, $sourceVersion);

        return view('flows.edit', compact('flow', 'editing', 'sourceVersion') + ['initial' => $editing['nodes']]);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        return $this->save($request, Flow::where('owner_id', $request->user()->uuid)->findOrFail($id));
    }

    public function previewSchedule(Request $request): JsonResponse
    {
        $data = $request->validate(WorkflowSchedule::rules(required: true));
        $dates = (new CronExpression($data['schedule_cron']))->getMultipleRunDates(3, now(), timeZone: $data['schedule_timezone']);

        return response()->json(array_map(fn (DateTimeInterface $date): string => Str::ucfirst(
            Carbon::instance($date)->locale('ru')->isoFormat('dd, D MMMM YYYY, HH:mm')
        ), $dates));
    }

    private function save(Request $request, Flow $flow): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'is_default' => ['boolean'],
            ...WorkflowSchedule::rules(),
            'flow_data' => ['required', 'string', 'max:1048576', 'json'],
            'publication_action' => ['sometimes', 'in:draft,publish'],
            'editor_revision' => ['required_with:source_version', 'integer', 'min:0'],
            'source_version' => [$flow->exists ? 'sometimes' : 'prohibited', 'integer', 'min:1'],
            'replace_draft' => ['sometimes', 'boolean'],
        ], [
            'schedule_timezone.timezone' => 'Выберите часовой пояс из списка.',
        ]);
        $data = json_decode($validated['flow_data'], true);
        if (! is_array($data)) {
            WorkflowGraph::invalid('Проверьте формат схемы.');
        }
        // Preserve creation of active flows by earlier clients. Editing a live flow requires explicit publication.
        $publish = isset($validated['publication_action'])
            ? $validated['publication_action'] === 'publish'
            : ! $flow->exists && $request->has('is_active');
        $flow = $this->publications->save($flow, $data, [
            'name' => $validated['name'],
            'is_active' => $request->boolean('is_active'),
            'is_default' => $request->boolean('is_default'),
            'schedule_cron' => $validated['schedule_cron'] ?? null,
            'schedule_timezone' => isset($validated['schedule_cron']) ? ($validated['schedule_timezone'] ?? config('app.timezone')) : null,
        ], $publish,
            expectedRevision: isset($validated['editor_revision']) ? (int) $validated['editor_revision'] : null,
            sourceVersion: isset($validated['source_version']) ? (int) $validated['source_version'] : null,
            replaceDraft: $request->boolean('replace_draft'),
        );

        return redirect()->route('flows.edit', $flow->id)->with('success',
            $publish ? "Опубликована версия {$flow->published_version}." : 'Черновик сохранён.');
    }

    public function versions(Request $request, string $id): View
    {
        $flow = Flow::where('owner_id', $request->user()->uuid)->findOrFail($id);
        $versions = DB::table('workflow_versions')->where('flow_id', $id)->orderByDesc('version')
            ->get(['version', 'published_at', 'restored_from']);
        if ($flow->published_version && $versions->isEmpty()) {
            $versions->push((object) ['version' => $flow->published_version, 'published_at' => null, 'restored_from' => null]);
        }

        return view('flows.versions', compact('flow', 'versions') + ['limit' => WorkflowPublications::VERSION_LIMIT]);
    }

    public function restore(Request $request, string $id, int $version): RedirectResponse
    {
        $request->validate(['editor_revision' => ['required', 'integer', 'min:0']]);
        $published = $this->publications->restore($request->user()->uuid, $id, $version, $request->integer('editor_revision'));

        return to_route('flows.versions', $id)->with('success', "Опубликована версия {$published} на основе версии {$version}.");
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        DB::transaction(function () use ($request, $id): void {
            $flow = Flow::where('owner_id', $request->user()->uuid)->lockForUpdate()->findOrFail($id);
            ProcessOptions::where('flow_id', $flow->id)->delete();
            $flow->delete();
        });

        return redirect()->route('flows.index')->with('success', 'Процесс удалён.');
    }
}
