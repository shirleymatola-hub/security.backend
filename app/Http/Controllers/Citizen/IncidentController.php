<?php

namespace App\Http\Controllers\Citizen;

use App\Http\Controllers\Controller;
use App\Http\Resources\SafeIncidentResource;
use App\Models\Incident;
use App\Models\Category;
use App\Models\Neighborhood;
use App\Services\AreaDeEstudoService;
use App\Services\AuditService;
use App\Services\IncidentAttachmentStorage;
use App\Services\IncidentCategoryClassifierService;
use App\Services\IncidentLocationService;
use App\Services\NotificationService;
use App\Http\Requests\StoreIncidentRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class IncidentController extends Controller
{
    public function __construct(
        private readonly IncidentLocationService $locationService,
        private readonly AreaDeEstudoService $areaDeEstudoService,
        private readonly IncidentCategoryClassifierService $classifier,
        private readonly IncidentAttachmentStorage $attachmentStorage
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $query = Incident::where('is_public', true)
            ->with('category');

        if ($request->boolean('unclassified')) {
            $query->whereNull('category_id');
        } elseif ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('incident_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('incident_date', '<=', $request->date_to);
        }

        $incidents = $query->latest('incident_date')->paginate(15);

        // Ocorrências públicas: serialização segura (sem autoria, agentes,
        // observações internas nem caminhos de ficheiros).
        $incidents->through(fn (Incident $incident): array => SafeIncidentResource::present($incident));

        return response()->json([
            'incidents' => $incidents,
            'categories' => Category::where('is_active', true)->get(),
        ]);
    }

    public function create(): JsonResponse
    {
        $legacy = Neighborhood::orderBy('name')->get(['id', 'name']);

        if (DB::getDriverName() !== 'pgsql') {
            return response()->json([
                'neighborhoods' => $legacy,
                'neighborhoods_legacy' => $legacy,
            ]);
        }

        $legacyByName = $legacy->keyBy(static fn (Neighborhood $item): string => trim((string) $item->name));
        $neighborhoods = collect($this->areaDeEstudoService->canonicalAreas())
            ->map(static function (array $area) use ($legacyByName): array {
                $name = trim((string) ($area['Bairro'] ?? ''));
                $legacyNeighborhood = $legacyByName->get($name);

                return [
                    'id' => $legacyNeighborhood?->id,
                    'area_estudo_id' => (int) $area['id'],
                    'name' => $name,
                    'source_ids' => $area['source_ids'],
                ];
            })
            ->values();

        return response()->json([
            'neighborhoods' => $neighborhoods,
            'neighborhoods_legacy' => $legacy,
        ]);
    }

    public function store(StoreIncidentRequest $request): JsonResponse
    {
        $location = $this->locationService->resolve($request->latitude, $request->longitude);

        $description = $request->description;

        $referenceCode = Incident::generateReferenceCode();
        $reportedBy = auth()->id();
        $isAnonymous = $request->boolean('is_anonymous');

        $classification = $this->classifier->classify($description);
        $categoryId = $request->input('category_id');
        $categorySource = $categoryId !== null ? 'manual' : null;

        if ($categoryId === null && $classification->assignable) {
            $categoryId = $classification->categoryId;
            $categorySource = 'automatic';
        }

        $incident = DB::transaction(function () use (
            $referenceCode,
            $description,
            $location,
            $request,
            $reportedBy,
            $isAnonymous,
            $categoryId
        ): Incident {
            $incident = Incident::create([
                'reference_code' => $referenceCode,
                'title' => 'Ocorrência ' . $referenceCode,
                'description' => $description,
                'category_id' => $categoryId,
                'priority' => $request->priority ?? 'medium',
                'latitude' => $location['coordinates']['latitude'],
                'longitude' => $location['coordinates']['longitude'],
                'address_detail' => $request->address_detail,
                'neighborhood' => $this->locationService->bairroIdentificado($location),
                'neighborhood_id' => $request->neighborhood_id,
                'area_estudo_id' => $location['area_estudo_id'],
                'police_station_id' => $location['police_station_id'],
                'incident_date' => \Carbon\Carbon::now(),
                'reported_by' => $reportedBy,
                'is_anonymous' => $isAnonymous,
                'is_public' => true,
            ]);

            $this->locationService->ensureNoStationForUnresolved($incident, $location);

            return $incident;
        });

        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                $path = $this->attachmentStorage->store($file, 'incidents');
                $incident->attachments()->create([
                    'file_path' => $path,
                    'file_type' => 'photo',
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType(),
                    'size' => $file->getSize(),
                ]);
            }
        }

        if ($request->hasFile('audio_file')) {
            $file = $request->file('audio_file');
            $path = $this->attachmentStorage->store($file, 'incidents/audio');
            $incident->attachments()->create([
                'file_path' => $path,
                'file_type' => 'audio',
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
            ]);
        }

        $incident->load('category');

        if ($categorySource === 'automatic') {
            $incident->logEvent(
                type: 'category_auto_assigned',
                description: 'Categoria atribuída automaticamente pelo classificador.',
                oldValue: null,
                newValue: $incident->category?->name,
                metadata: [
                    'source' => 'automatic',
                    'slug' => $classification->categorySlug,
                    'confidence' => round($classification->confidence, 3),
                    'score' => round($classification->score, 3),
                    'matched_terms' => $classification->matchedTerms,
                ],
            );
        } elseif ($categorySource === 'manual') {
            $incident->logEvent(
                type: 'category_manual_selected',
                description: 'Categoria seleccionada pelo cidadão.',
                oldValue: null,
                newValue: $incident->category?->name,
                metadata: ['source' => 'manual'],
            );
        } else {
            $incident->logEvent(
                type: 'category_suggested',
                description: 'Ocorrência mantida por classificar após análise automática.',
                metadata: [
                    'source' => 'automatic',
                    'reason' => $classification->reason,
                    'ambiguous' => $classification->ambiguous,
                    'confidence' => round($classification->confidence, 3),
                    'candidates' => $classification->candidates,
                ],
            );
        }

        NotificationService::notifyNewIncident($incident);

        AuditService::log(
            event: 'incident_created',
            entityType: Incident::class,
            entityId: $incident->id,
            description: "Ocorrência criada: {$incident->reference_code} — {$incident->title}",
            newValues: [
                'reference_code' => $incident->reference_code,
                'title' => $incident->title,
                'category_id' => $incident->category_id,
                'category_source' => $categorySource,
                'classification_confidence' => round($classification->confidence, 3),
                'classification_reason' => $classification->reason,
                'classification_ambiguous' => $classification->ambiguous,
                'priority' => $incident->priority,
                'status' => $incident->status,
                'is_anonymous' => $incident->is_anonymous,
                'location_status' => $location['status'],
                'bairro' => $this->locationService->bairroIdentificado($location),
                'bairro_declarado' => $request->neighborhood,
                'area_estudo_id' => $location['area_estudo_id'],
                'area_de_atuacao_id' => $location['area_de_atuacao_id'],
                'police_station_id' => $location['police_station_id'],
            ],
        );

        // Antes: redirect()->route('citizen.incidents.show', $incident)->with('success', ...)
        // O React navega para /citizen/incidents/{id}.
        return response()->json([
            'message' => 'Denúncia registada com sucesso. Referência: ' . $incident->reference_code,
            'incident' => SafeIncidentResource::present($incident),
            'classification' => array_merge($classification->toArray(), [
                'applied_source' => $categorySource,
            ]),
            'location_status' => $location['status'],
            'bairro' => $this->locationService->bairroIdentificado($location),
        ], 201);
    }

    public function show(Incident $incident): JsonResponse
    {
        if ((int) $incident->reported_by !== (int) auth()->id()) {
            abort(403);
        }
        // Anexos e actualizações são carregados, mas serializados sem
        // observações internas, identificação de agentes ou caminhos internos.
        $incident->load(['category', 'updates', 'attachments']);

        return response()->json([
            'incident' => SafeIncidentResource::present($incident),
        ]);
    }

    public function myIncidents(): JsonResponse
    {
        $incidents = auth()->user()->reportedIncidents()
            ->with('category')
            ->latest()
            ->paginate(15);

        $incidents->through(fn (Incident $incident): array => SafeIncidentResource::present($incident));

        return response()->json([
            'incidents' => $incidents,
        ]);
    }
}
