<?php

namespace App\Http\Controllers;

use App\Workflows\WorkflowDefinitions;
use App\Workflows\WorkflowPublications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

class FlowDiagramController extends Controller
{
    public function __construct(private readonly WorkflowPublications $publications) {}

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->diagram($this->owned($request, $id));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'iteration' => ['required', 'boolean']]);
        $flow = new Flow;
        $flow->owner_id = $request->user()->uuid;

        return $this->diagram($this->publications->save(
            $flow, WorkflowDefinitions::initial((bool) $data['iteration']),
            ['name' => $data['name'], 'is_active' => false, 'is_default' => false],
            publish: false, expectedRevision: null,
        ));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $flow = $this->owned($request, $id);
        $data = $request->validate([
            'editor_revision' => ['required', 'integer', 'min:0'],
            'flow_data' => ['required', 'string', 'max:1048576', 'json'],
        ]);
        $nodes = json_decode($data['flow_data'], true);
        abort_unless(is_array($nodes), 422, 'Проверьте формат схемы.');
        $attributes = $this->publications->editing($flow);
        unset($attributes['nodes']);

        return $this->diagram($this->publications->save(
            $flow, $nodes, $attributes, publish: false, expectedRevision: (int) $data['editor_revision'],
        ));
    }

    private function owned(Request $request, string $id): Flow
    {
        return Flow::where('owner_id', $request->user()->uuid)->findOrFail($id);
    }

    private function diagram(Flow $flow): JsonResponse
    {
        $definition = $this->publications->editing($flow);

        return response()->json([
            'id' => $flow->id, 'name' => $definition['name'], 'nodes' => $definition['nodes'],
            'editor_revision' => (int) $flow->editor_revision, 'has_draft' => $flow->draft_definition !== null,
            'published_version' => (int) $flow->published_version, 'is_active' => (bool) $flow->is_active,
        ])->header('Cache-Control', 'private, no-store');
    }
}
