<?php

namespace App\Http\Controllers\PostCommander;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Incident;
use App\Models\User;
use App\Http\Requests\ManagerUpdateIncidentRequest;
use App\Services\IncidentAssignmentService;
use App\Services\NotificationService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IncidentController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): JsonResponse
    {
        $stationId = auth()->user()->police_station_id;

        $query = Incident::where('police_station_id', $stationId)
            ->with(['category', 'reporter', 'assignee']);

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

        return response()->json(['incidents' => $query->latest()->paginate(15), 'categories' => Category::all()]);
    }

    public function show(Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);
        $incident->load(['category', 'reporter', 'assignee', 'updates.user', 'attachments', 'policeStation']);

        $spatial = null;
        if ($incident->police_station_id && $incident->latitude && $incident->longitude) {
            $row = DB::selectOne("SELECT ROUND(ST_Distance(ST_SetSRID(ST_MakePoint(i.longitude, i.latitude), 4326)::geography, ps.geometry::geography)::numeric, 2) AS distance_meters FROM incidents i CROSS JOIN police_stations ps WHERE i.id = ? AND ps.id = ?", [$incident->id, $incident->police_station_id]);
            if ($row) {
                $distance = (float) $row->distance_meters;
                $spatial = ['station_name' => $incident->policeStation->name ?? '-', 'distance' => $distance, 'formatted_distance' => number_format($distance, 2, ',', '.'), 'within_coverage' => $distance <= 1000, 'analytical_only' => true, 'coverage_radius_m' => 1000];
            }
        }

        $officers = User::whereHas('roles', fn ($q) => $q->where('name', 'police')->where('guard_name', 'web'))
            ->where('status', 'active')
            ->where('police_station_id', auth()->user()->police_station_id)
            ->get();
        return response()->json(['incident' => $incident, 'spatial' => $spatial, 'officers' => $officers]);
    }

    public function update(ManagerUpdateIncidentRequest $request, Incident $incident): JsonResponse
    {
        $this->authorize('update', $incident);
        $oldStatus = $incident->status;
        $oldPriority = $incident->priority;
        if (in_array($oldStatus, ['resolved', 'archived'], true) && $request->status !== $oldStatus) {
            throw ValidationException::withMessages(['status' => 'Reabertura de ocorrência concluída/arquivada requer fluxo autorizado.']);
        }

        DB::transaction(function () use ($request, $incident, $oldStatus, $oldPriority) {
            $incident->updates()->create(['user_id' => auth()->id(), 'status' => $request->status, 'observation' => $request->observation]);
            $updates = ['status' => $request->status, 'priority' => $request->priority];
            if ($request->status === 'resolved' && $oldStatus !== 'resolved') $updates['resolved_at'] = now();
            if ($oldStatus === 'resolved' && $request->status !== 'resolved') $updates['resolved_at'] = null;
            $incident->update($updates);
            if ($oldStatus !== $request->status) $incident->logEvent('status_changed', $request->observation, auth()->id(), $oldStatus, $request->status);
            if ($oldPriority !== $request->priority) $incident->logEvent('priority_changed', "Prioridade alterada de {$oldPriority} para {$request->priority}", auth()->id(), $oldPriority, $request->priority);
            if ($request->status === 'resolved' && $oldStatus !== 'resolved') $incident->logEvent('resolved', $request->observation, auth()->id());
        });

        $fresh = $incident->fresh();
        if ($request->status === 'resolved' && $oldStatus !== 'resolved') NotificationService::notifyResolved($fresh, $request->observation);
        elseif ($oldStatus !== $request->status) NotificationService::notifyStatusChanged($fresh, $request->observation);

        return response()->json(['message' => 'Ocorrência atualizada com sucesso.', 'incident' => $fresh]);
    }

    public function assign(Request $request, Incident $incident, IncidentAssignmentService $assignmentService): JsonResponse
    {
        $this->authorize('assign', $incident);
        $validated = $request->validate(['assigned_to' => 'required|integer', 'observation' => 'nullable|string']);
        $officer = $assignmentService->assertAssignablePoliceOfficer(auth()->user(), $incident, (int) $validated['assigned_to']);
        if (in_array($incident->status, ['resolved', 'archived'], true)) {
            throw ValidationException::withMessages(['status' => 'Não é possível atribuir uma ocorrência concluída/arquivada sem reabertura autorizada.']);
        }
        $oldAssigned = $incident->assigned_to;
        DB::transaction(function () use ($incident, $officer, $oldAssigned, $validated) {
            $incident->update(['assigned_to' => $officer->id, 'status' => 'investigating']);
            $incident->logEvent($oldAssigned ? 'reassigned' : 'assigned', $validated['observation'] ?? "Atribuída a {$officer->name}", auth()->id(), $oldAssigned ? (string) $oldAssigned : null, (string) $officer->id, ['assigned_to_name' => $officer->name, 'assigned_to_role' => 'police']);
            $incident->updates()->create(['user_id' => auth()->id(), 'status' => 'investigating', 'observation' => $validated['observation'] ?? "Atribuída a {$officer->name}"]);
        });
        NotificationService::notifyAssignedOfficer($incident, $officer->id);
        return response()->json(['message' => 'Ocorrência atribuída com sucesso.', 'incident' => $incident->fresh()]);
    }

    public function stationIncidents(\App\Services\MapService $mapService): JsonResponse
    {
        $stationId = auth()->user()->police_station_id;
        return response()->json($mapService->getIncidentsGeoJson($stationId, [], auth()->id(), false));
    }

    public function agents(): JsonResponse
    {
        $stationId = auth()->user()->police_station_id;
        $officers = User::where('police_station_id', $stationId)
            ->where('status', 'active')
            ->whereHas('roles', fn ($q) => $q->where('name', 'police')->where('guard_name', 'web'))
            ->withCount(['assignedIncidents' => function ($query) use ($stationId) {
                $query->where('incidents.police_station_id', $stationId);
            }])->get();
        return response()->json(['officers' => $officers]);
    }
}
