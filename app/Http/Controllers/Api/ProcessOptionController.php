<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;

class ProcessOptionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ProcessOptions::where('owner_id', auth()->user()->uuid)->whereNull('flow_id');

        if ($request->filled('subsystem_id')) {
            $query->where('subsystem_id', $request->input('subsystem_id'));
        }

        return response()->json(
            $query->orderBy('name')->get(['id', 'name', 'subsystem_id', 'options', 'mapping'])
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subsystem_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'options' => ['nullable', 'array'],
            'mapping' => ['nullable', 'array'],
        ]);

        $processOption = new ProcessOptions([
            'subsystem_id' => $validated['subsystem_id'],
            'name' => $validated['name'],
            'options' => $validated['options'] ?? [],
            'mapping' => $validated['mapping'] ?? [],
        ]);
        $processOption->incrementing = false;
        $processOption->owner_id = $request->user()->uuid;
        $processOption->save();

        return response()->json($processOption, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $processOption = ProcessOptions::where('owner_id', auth()->user()->uuid)->whereNull('flow_id')->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'options' => ['sometimes', 'array'],
            'mapping' => ['sometimes', 'array'],
        ]);

        $processOption->update($validated);

        return response()->json($processOption);
    }

    public function destroy(string $id): JsonResponse
    {
        $processOption = ProcessOptions::where('owner_id', auth()->user()->uuid)->whereNull('flow_id')->findOrFail($id);
        $processOption->delete();

        return response()->json(null, 204);
    }
}
