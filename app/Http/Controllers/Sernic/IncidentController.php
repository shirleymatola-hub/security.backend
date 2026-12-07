<?php

namespace App\Http\Controllers\Sernic;

use App\Http\Controllers\Controller;
use App\Models\Incident;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IncidentController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): JsonResponse
    {
        $user = auth()->user();

        $query = Incident::where('assigned_to', $user->id)
            ->with(['category', 'reporter:id,name', 'policeStation:id,name']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('reference_code', 'like', "%{$search}%")
                  ->orWhere('title', 'like', "%{$search}%");
            });
        }
        if ($request->boolean('unclassified')) $query->whereNull('category_id');
        elseif ($request->filled('category_id')) $query->where('category_id', $request->category_id);
        if ($request->filled('status')) $query->where('status', $request->status);
        if ($request->filled('priority')) $query->where('priority', $request->priority);

        return response()->json(['incidents' => $query->latest()->paginate(15)]);
    }

    public function show(Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);

        if ((int) $incident->assigned_to !== (int) auth()->id()) {
            abort(403, 'Acesso negado a esta ocorrência.');
        }

        $incident->load([
            'category',
            'reporter:id,name,email,phone',
            'assignee:id,name',
            'updates.user:id,name',
            'attachments',
            'policeStation:id,name',
        ]);

        return response()->json(['incident' => $incident]);
    }
}
