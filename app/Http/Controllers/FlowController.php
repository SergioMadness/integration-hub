<?php

namespace App\Http\Controllers;

use App\Workflows\WorkflowGraph;
use App\Workflows\WorkflowPublications;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;

class FlowController extends Controller
{
    public function __construct(private readonly WorkflowPublications $publications) {}

    public function index(Request $request): View
    {
        $flows = Flow::where('owner_id', $request->user()->uuid)->latest()->paginate(20);

        return view('flows.index', compact('flows'));
    }

    public function create(Request $request): View
    {
        $initial = ['start' => ['id' => 'start', 'subsystem' => 'start', 'next' => [], 'prev' => [], '_ui' => ['x' => 48, 'y' => 84]]];

        if ($request->query('template') === 'orders') {
            $initial['start']['_ui']['inputTemplate'] = json_encode(['order' => ['total' => 150]], JSON_THROW_ON_ERROR);
            $initial['start']['next'] = ['check-total'];
            $initial['check-total'] = [
                'id' => 'check-total', 'subsystem' => 'condition', 'next' => ['priority', 'normal'],
                'condition' => [['field' => 'original.order.total', 'operation' => '>=', 'value1' => 100, 'result' => ['priority']]],
                '_ui' => ['x' => 335, 'y' => 84, 'label' => 'Проверить сумму'],
            ];
            foreach (['priority' => 'Приоритетный заказ', 'normal' => 'Обычный заказ'] as $id => $label) {
                $initial[$id] = [
                    'id' => $id, 'subsystem' => 'default-values', 'next' => [],
                    '_process_options' => ['map' => ['queue' => $id]],
                    '_ui' => ['x' => 660, 'y' => $id === 'priority' ? 40 : 210, 'label' => $label],
                ];
            }
        }

        return view('flows.create', compact('initial'));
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

        $editing = $this->publications->editing($flow);

        return view('flows.edit', ['flow' => $flow, 'initial' => $editing['nodes'], 'editing' => $editing]);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        return $this->save($request, Flow::where('owner_id', $request->user()->uuid)->findOrFail($id));
    }

    private function save(Request $request, Flow $flow): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'is_default' => ['boolean'],
            'flow_data' => ['required', 'string', 'max:1048576', 'json'],
            'publication_action' => ['sometimes', 'in:draft,publish'],
            'editor_revision' => ['sometimes', 'integer', 'min:0'],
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
        ], $publish, isset($validated['editor_revision']) ? (int) $validated['editor_revision'] : null);

        return redirect()->route('flows.edit', $flow->id)->with('success',
            $publish ? "Опубликована версия {$flow->published_version}." : 'Черновик сохранён.');
    }

    public function versions(Request $request, string $id): View
    {
        $flow = Flow::where('owner_id', $request->user()->uuid)->findOrFail($id);
        $versions = DB::table('workflow_versions')->where('flow_id', $id)->orderByDesc('version')
            ->paginate(20, ['version', 'published_at', 'restored_from']);

        return view('flows.versions', compact('flow', 'versions'));
    }

    public function restore(Request $request, string $id, int $version): RedirectResponse
    {
        $request->validate(['editor_revision' => ['required', 'integer', 'min:0']]);
        $this->publications->restore($request->user()->uuid, $id, $version, $request->integer('editor_revision'));

        return to_route('flows.versions', $id)->with('success', "Восстановлена версия {$version}.");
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
