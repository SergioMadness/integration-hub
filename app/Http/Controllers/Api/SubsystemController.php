<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Workflows\WorkflowDefinitions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

class SubsystemController extends Controller
{
    public function index(Request $request, WorkflowDefinitions $definitions): JsonResponse
    {
        $catalog = $definitions->catalog();
        $flows = Flow::where('owner_id', $request->user()->uuid);
        if (Str::isUuid($current = $request->query('current_flow'))) {
            $flows->where('id', '!=', $current);
        }
        $catalog['run-workflow']['options']['flow_id']['choices'] = $flows->orderBy('name')->get(['id', 'name', 'is_active'])
            ->mapWithKeys(fn (Flow $flow): array => [$flow->id => $flow->is_active ? $flow->name : $flow->name.' (неактивен)']);
        $connections = ExternalConnection::where('owner_id', $request->user()->uuid)->orderBy('name')->get(['id', 'kind', 'name']);
        foreach ($catalog as &$block) {
            if (($block['options']['connection_id']['type'] ?? null) === 'connection') {
                $kind = $block['options']['connection_id']['kind'];
                $block['options']['connection_id']['choices'] = $connections->where('kind', $kind)->pluck('name', 'id');
            }
        }

        return response()->json(array_values($catalog))->header('Cache-Control', 'private, no-store');
    }
}
