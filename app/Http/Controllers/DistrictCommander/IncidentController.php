<?php

namespace App\Http\Controllers\DistrictCommander;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\District;
use App\Models\Incident;
use App\Models\PoliceStation;
use App\Models\User;
use App\Http\Requests\ManagerUpdateIncidentRequest;
use App\Services\IncidentAssignmentService;
use App\Services\MapService;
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
        $user = auth()->user();
        $districtId = $user->district_id;
        $stationIds = PoliceStation::where('district_id', $districtId)->withinStudyArea()->pluck('id');

        $query = Incident::whereIn('police_station_id', $stationIds)
            ->with(['category', 'reporter', 'assignee', 'policeStation']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('reference_code', 'like', "%{$search}%")->orWhere('title', 'like', "%{$search}%");
            });
        }
        if ($request->boolean('unclassified')) $query->whereNull('category_id');
        elseif ($request->filled('category_id')) $query->where('category_id', $request->category_id);
        if ($request->filled('status')) $query->where('status', $request->status);
        if ($request->filled('priority')) $query->where('priority', $request->priority);
        if ($request->filled('police_station_id')) $query->where('police_station_id', $request->police_station_id);
        if ($request->filled('date_from')) $query->where('created_at', '>=', $request->date_from);
        if ($request->filled('date_to')) $query->where('created_at', '<=', $request->date_to);

        $incidents = $query->latest()->paginate(15);
        $categories = Category::where('is_active', true)->orderBy('name')->get();
        $stations = PoliceStation::where('district_id', $districtId)->withinStudyArea()->where('is_active', true)->orderBy('name')->get();

        return response()->json([
            'incidents' => $incidents,
            'categories' => $categories,
            'stations' => $stations,
            'allCategories' => Category::all(),
        ]);
    }

    public function show(Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);
        $incident->load(['category', 'reporter', 'assignee', 'updates.user', 'attachments', 'policeStation.commander']);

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
            ->where('police_station_id', $incident->police_station_id)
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

    public function stations(): JsonResponse
    {
        $user = auth()->user();
        $districtId = $user->district_id;

        $stations = PoliceStation::with('commander')
            ->where('district_id', $districtId)->withinStudyArea()->where('is_active', true)
            ->where('tipo_posto', 'Esquadra da PRM')
            ->withCount('incidents')->withCount('officers')->orderBy('name')->get();

        $district = District::find($districtId);
        $districtBoundary = null;
        if ($district && $district->geometry) {
            $row = DB::selectOne("SELECT ST_AsGeoJSON(geometry) AS geometry FROM districts WHERE id = ?", [$districtId]);
            if ($row) $districtBoundary = ['type' => 'Feature', 'geometry' => json_decode($row->geometry, true), 'properties' => ['name' => $district->name]];
        }
        $neighborhoods = [];
        $neighborhoodRows = DB::select("SELECT id, name, ST_AsGeoJSON(geometry) AS geometry FROM neighborhoods WHERE district_id = ? AND geometry IS NOT NULL", [$districtId]);
        foreach ($neighborhoodRows as $row) {
            $neighborhoods[] = ['type' => 'Feature', 'id' => $row->id, 'geometry' => json_decode($row->geometry, true), 'properties' => ['id' => $row->id, 'name' => $row->name]];
        }
        return response()->json(['stations' => $stations, 'districtBoundary' => $districtBoundary, 'neighborhoods' => $neighborhoods, 'districtName' => $district?->name ?? '']);
    }

    public function incidentsJson(MapService $mapService): JsonResponse
    {
        $districtId = auth()->user()->district_id;
        $stationIds = PoliceStation::where('district_id', $districtId)->withinStudyArea()->pluck('id')->toArray();
        $incidents = Incident::whereIn('police_station_id', $stationIds)->whereNotNull('latitude')->whereNotNull('longitude')
            ->with(['category:id,name,slug,color,icon', 'policeStation:id,name'])->get();
        $features = $incidents->map(function ($incident) {
            $category = $incident->category;
            return [
                'type' => 'Feature',
                'geometry' => ['type' => 'Point', 'coordinates' => [(float) $incident->longitude, (float) $incident->latitude]],
                'properties' => [
                    'id' => $incident->id,
                    'reference_code' => $incident->reference_code,
                    'title' => $incident->title,
                    'description' => $incident->description,
                    'priority' => $incident->priority,
                    'status' => $incident->status,
                    'category' => $category?->name,
                    'category_color' => $category?->color ?? '#115cb9',
                    'category_icon' => $category?->icon ?? 'warning',
                    'address' => $incident->address_detail,
                    'neighborhood' => $incident->neighborhood,
                    'incident_date' => $incident->incident_date?->format('d/m/Y H:i'),
                    'station_name' => $incident->policeStation?->name ?? '',
                    'marker_color' => config("map.marker_colors.{$incident->priority}", '#115cb9'),
                    'is_assigned_to_me' => false,
                ],
            ];
        });
        return response()->json(['type' => 'FeatureCollection', 'features' => $features->toArray()]);
    }
}
