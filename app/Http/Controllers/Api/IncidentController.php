<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SafeIncidentResource;
use App\Models\Incident;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IncidentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Incident::where('is_public', true)
            ->with('category:id,name,slug,color,icon');

        if ($request->boolean('unclassified')) {
            $query->whereNull('category_id');
        } elseif ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->priority);
        }

        if ($request->filled('neighborhood')) {
            $query->where('neighborhood', $request->neighborhood);
        }
        $incidents = $query->latest('incident_date')->get();

        // Ocorrências públicas: não expor identificadores internos nem dados operacionais.
        $incidents->each(fn (Incident $incident) => $incident->makeHidden([
            'reported_by',
            'assigned_to',
            'police_station_id',
            'is_anonymous',
        ]));

        return response()->json($incidents);
    }

    public function show(Request $request, Incident $incident): JsonResponse
    {
        if (!$incident->is_public && !$request->user()->can('view', $incident)) {
            return response()->json(['error' => 'Não autorizado.'], 403);
        }

        // Contexto público: sem observações internas, agentes ou caminhos internos.
        $incident->load(['category', 'updates', 'attachments']);

        return response()->json(SafeIncidentResource::present($incident));
    }

    public function categories(): JsonResponse
    {
        $categories = Category::where('is_active', true)
            ->withCount('incidents')
            ->get();

        return response()->json($categories);
    }
}
