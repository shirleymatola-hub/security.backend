<?php

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Incident;
use App\Models\User;
use App\Http\Requests\ManagerUpdateIncidentRequest;
use App\Http\Requests\UpdateIncidentCategoryRequest;
use App\Services\AuditService;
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

        $incidents = $query->latest()->paginate(15);

        $incidents->getCollection()->transform(function (Incident $incident) {
            if ($incident->is_anonymous) {
                $incident->setRelation('reporter', null);
                $incident->makeHidden('reported_by');
            }
            return $incident;
        });

        return response()->json([
            'incidents' => $incidents,
            'categories' => Category::all(),
        ]);
    }

    public function show(Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);

        $incident->load(['category', 'reporter', 'assignee', 'updates.user', 'attachments', 'policeStation', 'events.user']);

        if ($incident->is_anonymous) {
            $incident->setRelation('reporter', null);
            $incident->makeHidden('reported_by');
        }

        $spatial = null;

        if ($incident->police_station_id && $incident->latitude && $incident->longitude) {
            $row = DB::selectOne("
                SELECT ROUND(
                    ST_Distance(
                        ST_SetSRID(ST_MakePoint(i.longitude, i.latitude), 4326)::geography,
                        ps.geometry::geography
                    )::numeric, 2
                ) AS distance_meters
                FROM incidents i
                CROSS JOIN police_stations ps
                WHERE i.id = ? AND ps.id = ?
            ", [$incident->id, $incident->police_station_id]);

            if ($row) {
                $distance = (float) $row->distance_meters;
                $spatial = [
                    'station_name' => $incident->policeStation->name ?? '-',
                    'distance' => $distance,
                    'formatted_distance' => number_format($distance, 2, ',', '.'),
                    'within_coverage' => $distance <= 1000,
                    'analytical_only' => true,
                    'coverage_radius_m' => 1000,
                ];
            }
        }

        $stationOfficers = User::where('police_station_id', auth()->user()->police_station_id)
            ->where('status', 'active')
            ->whereHas('roles', fn($q) => $q->where('name', 'police'))
            ->get();

        $sernicOfficers = User::where('status', 'active')
            ->whereHas('roles', fn($q) => $q->where('name', 'sernic_officer'))
            ->get();

        return response()->json([
            'incident' => $incident,
            'spatial' => $spatial,
            'stationOfficers' => $stationOfficers,
            'sernicOfficers' => $sernicOfficers,
        ]);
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
            $incident->updates()->create([
                'user_id' => auth()->id(),
                'status' => $request->status,
                'observation' => $request->observation,
            ]);

            $updates = [
                'status' => $request->status,
                'priority' => $request->priority,
            ];
            if ($request->status === 'pending') {
                $updates['assigned_to'] = null;
            }
            if ($request->status === 'resolved' && $oldStatus !== 'resolved') {
                $updates['resolved_at'] = now();
            }
            if ($oldStatus === 'resolved' && $request->status !== 'resolved') {
                $updates['resolved_at'] = null;
            }

            $incident->update($updates);

            if ($oldStatus !== $request->status) {
                $incident->logEvent('status_changed', $request->observation, auth()->id(), $oldStatus, $request->status);
            }

            if ($oldPriority !== $request->priority) {
                $incident->logEvent('priority_changed', "Prioridade alterada de {$oldPriority} para {$request->priority}", auth()->id(), $oldPriority, $request->priority);
            }

            if ($request->status === 'resolved' && $oldStatus !== 'resolved') {
                $incident->logEvent('resolved', $request->observation, auth()->id());
            }
        });

        $fresh = $incident->fresh()->load('category');
        if ($request->status === 'resolved' && $oldStatus !== 'resolved') {
            NotificationService::notifyResolved($fresh, $request->observation);
        } elseif ($oldStatus !== $request->status) {
            NotificationService::notifyStatusChanged($fresh, $request->observation);
        }

        return response()->json([
            'message' => 'Ocorrencia atualizada com sucesso.',
            'incident' => $fresh,
        ]);
    }

    public function updateCategory(UpdateIncidentCategoryRequest $request, Incident $incident): JsonResponse
    {
        $this->authorize('update', $incident);

        $oldCategory = $incident->category;
        $oldCategoryId = $incident->category_id;
        $newCategory = Category::findOrFail($request->integer('category_id'));
        $observation = $request->input('observation');

        if ($oldCategoryId === null) {
            $eventType = 'category_assigned';
            $message = 'Categoria atribuída com sucesso.';
        } elseif ((int) $oldCategoryId === (int) $newCategory->id) {
            $eventType = 'category_confirmed';
            $message = 'Categoria confirmada com sucesso.';
        } else {
            $eventType = 'category_corrected';
            $message = 'Categoria corrigida com sucesso.';
        }

        $metadata = [
            'source' => 'manual',
            'previous_category_id' => $oldCategoryId,
            'previous_category_name' => $oldCategory?->name,
            'new_category_id' => $newCategory->id,
            'new_category_name' => $newCategory->name,
            'observation' => $observation,
            'changed_at' => now()->toIso8601String(),
        ];

        DB::transaction(function () use ($incident, $newCategory, $eventType, $message, $metadata, $oldCategoryId, $oldCategory, $observation) {
            $incident->update(['category_id' => $newCategory->id]);

            $incident->logEvent(
                type: $eventType,
                description: $observation,
                userId: auth()->id(),
                oldValue: $oldCategory?->name,
                newValue: $newCategory->name,
                metadata: $metadata,
            );

            AuditService::log(
                event: $eventType,
                entityType: Incident::class,
                entityId: $incident->id,
                description: "{$message} Ocorrência {$incident->reference_code}.",
                oldValues: [
                    'category_id' => $oldCategoryId,
                    'category_name' => $oldCategory?->name,
                ],
                newValues: [
                    'category_id' => $newCategory->id,
                    'category_name' => $newCategory->name,
                    'classification_source' => 'manual',
                    'observation' => $observation,
                    'changed_at' => $metadata['changed_at'],
                ],
                userId: auth()->id(),
            );
        });

        return response()->json([
            'message' => $message,
            'incident' => $incident->fresh()->load('category'),
        ]);
    }

    public function assign(Request $request, Incident $incident, IncidentAssignmentService $assignmentService): JsonResponse
    {
        $this->authorize('assign', $incident);

        $validated = $request->validate([
            'assigned_to' => 'required|integer',
            'observation' => 'nullable|string',
        ]);

        $officer = $assignmentService->assertAssignablePoliceOfficer(auth()->user(), $incident, (int) $validated['assigned_to']);
        $oldAssigned = $incident->assigned_to;

        if (in_array($incident->status, ['resolved', 'archived'], true)) {
            throw ValidationException::withMessages(['status' => 'Não é possível atribuir uma ocorrência concluída/arquivada sem reabertura autorizada.']);
        }

        DB::transaction(function () use ($incident, $officer, $oldAssigned, $validated) {
            $incident->update(['assigned_to' => $officer->id, 'status' => 'investigating']);

            $incident->logEvent(
                $oldAssigned ? 'reassigned' : 'assigned',
                $validated['observation'] ?? "Atribuída a {$officer->name}",
                auth()->id(),
                $oldAssigned ? (string) $oldAssigned : null,
                (string) $officer->id,
                ['assigned_to_name' => $officer->name, 'assigned_to_role' => 'police']
            );

            $incident->updates()->create([
                'user_id' => auth()->id(),
                'status' => 'investigating',
                'observation' => $validated['observation'] ?? "Atribuída a {$officer->name}",
            ]);
        });

        NotificationService::notifyAssignedOfficer($incident, $officer->id);

        return response()->json([
            'message' => 'Ocorrencia atribuida com sucesso.',
            'incident' => $incident->fresh(),
        ]);
    }

    public function forwardToSernic(Request $request, Incident $incident, IncidentAssignmentService $assignmentService): JsonResponse
    {
        $this->authorize('update', $incident);

        $validated = $request->validate([
            'assigned_to' => 'required|integer',
            'reason' => 'required|string|max:500',
            'observation' => 'nullable|string',
            'priority' => 'required|in:low,medium,high,urgent',
        ]);

        $officer = $assignmentService->assertAssignableSernicOfficer(auth()->user(), $incident, (int) $validated['assigned_to']);
        $oldAssigned = $incident->assigned_to;
        $observation = $validated['observation'] ?? null;

        DB::transaction(function () use ($incident, $validated, $officer, $oldAssigned, $observation) {
            $incident->update([
                'assigned_to' => $officer->id,
                'status' => 'investigating',
                'priority' => $validated['priority'],
                'resolved_at' => null,
            ]);

            $incident->updates()->create([
                'user_id' => auth()->id(),
                'status' => 'investigating',
                'observation' => "Encaminhada para SERNIC. Motivo: {$validated['reason']}" . ($observation ? " | {$observation}" : ''),
            ]);

            $incident->logEvent(
                'forwarded_to_sernic',
                $validated['reason'],
                auth()->id(),
                $oldAssigned ? (string) $oldAssigned : null,
                (string) $officer->id,
                [
                    'reason' => $validated['reason'],
                    'observation' => $observation,
                    'sernic_officer' => $officer->name,
                ]
            );
        });

        NotificationService::notifyForwardedToSernic($incident, $validated['reason']);

        return response()->json([
            'message' => 'Ocorrencia encaminhada para SERNIC com sucesso.',
            'incident' => $incident->fresh(),
        ]);
    }

    public function receive(Incident $incident): JsonResponse
    {
        $this->authorize('update', $incident);

        $incident->logEvent('received', 'Ocorrencia recebida pelo Chefe de Permanencia', auth()->id());

        return response()->json(['message' => 'Ocorrencia recebida e registrada.']);
    }

    public function markViewed(Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);

        $alreadyViewed = $incident->events()->where('type', 'viewed')->exists();
        if (!$alreadyViewed) {
            $incident->logEvent('viewed', 'Ocorrencia visualizada pelo Chefe de Permanencia', auth()->id());
        }

        return response()->json(['ok' => true]);
    }

    public function stationIncidents(): JsonResponse
    {
        $stationId = auth()->user()->police_station_id;

        $incidents = Incident::where('police_station_id', $stationId)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->with('category:id,name,slug,color,icon')
            ->get()
            ->map(fn($i) => [
                'type' => 'Feature',
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [(float) $i->longitude, (float) $i->latitude],
                ],
                'properties' => [
                    'id' => $i->id,
                    'reference_code' => $i->reference_code,
                    'title' => $i->title,
                    'status' => $i->status,
                    'priority' => $i->priority,
                    'category' => $i->category?->name ?? 'Sem categoria',
                    'category_icon' => $i->category?->icon ?? 'alert-circle',
                    'category_color' => $i->category?->color ?? '#6b7280',
                    'created_at' => $i->created_at->format('d/m/Y H:i'),
                ],
            ]);

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $incidents,
        ]);
    }
}
