<?php

namespace App\Http\Controllers;

use App\Models\WorkflowTemplate;
use App\Workflows\WorkflowDefinitions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;

class WorkflowTemplateController extends Controller
{
    public function index(): View
    {
        return view('flows.templates', [
            'templates' => WorkflowTemplate::orderBy('name')->get(['id', 'name', 'description']),
        ]);
    }

    public function edit(WorkflowTemplate $template): View
    {
        return view('flows.editor', [
            'managedTemplate' => $template,
            'editing' => $template->only('name', 'is_active', 'is_default'),
            'initial' => $template->nodes,
        ]);
    }

    public function catalog(WorkflowDefinitions $definitions): JsonResponse
    {
        return response()->json(array_values($definitions->templateCatalog()));
    }

    public function update(Request $request, WorkflowTemplate $template, WorkflowDefinitions $definitions): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:1000'],
            'is_active' => ['required', 'boolean'],
            'is_default' => ['required', 'boolean'],
            'flow_data' => ['required', 'string', 'max:1048576', 'json'],
            'revision' => ['required', 'integer', 'min:0'],
        ]);
        $nodes = json_decode($data['flow_data'], true);
        if (! is_array($nodes)) {
            WorkflowGraph::invalid('Проверьте формат схемы.');
        }
        $graph = $definitions->graph($nodes, forTemplate: true);
        DB::transaction(function () use ($template, $data, $graph): void {
            $locked = WorkflowTemplate::lockForUpdate()->findOrFail($template->id);
            abort_if($locked->revision !== (int) $data['revision'], 409, 'Шаблон изменился. Откройте последнюю версию перед сохранением.');
            $locked->fill([
                'name' => $data['name'], 'description' => $data['description'], 'nodes' => $graph->nodes,
                'is_active' => $data['is_active'], 'is_default' => $data['is_default'],
            ]);
            $locked->revision++;
            $locked->save();
        });

        return to_route('templates.edit', $template)->with('success', 'Шаблон сохранён и доступен для новых процессов.');
    }
}
