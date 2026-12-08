<?php

namespace App\Http\Controllers\PublicSite;

use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Models\Neighborhood;
use App\Services\AreaDeEstudoService;
use App\Services\AuditService;
use App\Services\IncidentAttachmentStorage;
use App\Services\IncidentCategoryClassifierService;
use App\Services\IncidentLocationService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Denúncia anónima (antigas closures GET/POST /denuncia-anonima do routes/web.php).
 */
class AnonymousReportController extends Controller
{
    public function __construct(
        private readonly IncidentLocationService $locationService,
        private readonly AreaDeEstudoService $areaDeEstudoService,
        private readonly IncidentCategoryClassifierService $classifier,
        private readonly IncidentAttachmentStorage $attachmentStorage
    ) {
    }

    /**
     * Bairros (com distrito) para o formulário da denúncia anónima.
     */
    public function neighborhoods(): JsonResponse
    {
        $legacy = Neighborhood::with('district')->get()
            ->makeHidden(['geometry', 'boundary']);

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
                    'district' => $legacyNeighborhood?->district,
                ];
            })
            ->values();

        return response()->json([
            'neighborhoods' => $neighborhoods,
            'neighborhoods_legacy' => $legacy,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'description' => 'required_without:audio_file|string|nullable',
            'category_id' => [
                'nullable',
                Rule::exists('categories', 'id')->where(
                    fn ($query) => $query->where('is_active', true)
                ),
            ],
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'address_detail' => 'nullable|string|max:255',
            'neighborhood' => 'nullable|string|max:255',
            'neighborhood_id' => 'nullable|exists:neighborhoods,id',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|mimes:jpg,jpeg,png,webp|max:5120',
            'audio_file' => 'nullable|file|mimes:webm,ogg,wav|max:10240',
        ], [
            'latitude.required' => 'A latitude é obrigatória.',
            'latitude.numeric' => 'A latitude deve ser um número válido.',
            'latitude.between' => 'A latitude deve estar entre -90 e 90.',
            'longitude.required' => 'A longitude é obrigatória.',
            'longitude.numeric' => 'A longitude deve ser um número válido.',
            'longitude.between' => 'A longitude deve estar entre -180 e 180.',
            'category_id.exists' => 'A categoria selecionada não existe ou está inactiva.',
        ]);

        $location = $this->locationService->resolve($validated['latitude'], $validated['longitude']);

        $description = $validated['description'] ?? null;

        $referenceCode = 'ANON-' . strtoupper(uniqid());
        $declaredNeighborhood = $validated['neighborhood'] ?? null;

        $classification = $this->classifier->classify($description);
        $categoryId = $validated['category_id'] ?? null;
        $categorySource = $categoryId !== null ? 'manual' : null;

        if ($categoryId === null && $classification->assignable) {
            $categoryId = $classification->categoryId;
            $categorySource = 'automatic';
        }

        $incident = DB::transaction(function () use (
            $referenceCode,
            $description,
            $location,
            $validated,
            $declaredNeighborhood,
            $categoryId
        ): Incident {
            $incident = Incident::create([
                'reference_code' => $referenceCode,
                'title' => 'Denúncia Anónima ' . $referenceCode,
                'description' => $description,
                'category_id' => $categoryId,
                'priority' => 'medium',
                'status' => 'pending',
                'latitude' => $location['coordinates']['latitude'],
                'longitude' => $location['coordinates']['longitude'],
                'address_detail' => $validated['address_detail'] ?? null,
                'neighborhood' => $this->locationService->bairroIdentificado($location),
                'neighborhood_id' => $validated['neighborhood_id'] ?? null,
                'area_estudo_id' => $location['area_estudo_id'],
                'police_station_id' => $location['police_station_id'],
                'incident_date' => Carbon::now(),
                'is_anonymous' => true,
                'is_public' => true,
            ]);

            $this->locationService->ensureNoStationForUnresolved($incident, $location);

            return $incident;
        });

        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                $path = $this->attachmentStorage->store($file, 'incidents/anonymous');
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
            $path = $this->attachmentStorage->store($file, 'incidents/anonymous/audio');
            $incident->attachments()->create([
                'file_path' => $path,
                'file_type' => 'audio',
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
            ]);
        }

        $incident->refresh()->load('category');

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
                description: 'Categoria seleccionada no momento da denúncia.',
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

        AuditService::log(
            event: 'incident_created',
            entityType: Incident::class,
            entityId: $incident->id,
            description: "Denúncia anónima criada: {$incident->title} ({$incident->reference_code})",
            newValues: [
                'reference_code' => $incident->reference_code,
                'category_id' => $incident->category_id,
                'category_source' => $categorySource,
                'classification_confidence' => round($classification->confidence, 3),
                'classification_reason' => $classification->reason,
                'classification_ambiguous' => $classification->ambiguous,
                'priority' => $incident->priority,
                'is_anonymous' => true,
                'location_status' => $location['status'],
                'bairro' => $this->locationService->bairroIdentificado($location),
                'bairro_declarado' => $declaredNeighborhood,
                'area_estudo_id' => $location['area_estudo_id'],
                'area_de_atuacao_id' => $location['area_de_atuacao_id'],
                'police_station_id' => $location['police_station_id'],
            ],
        );

        NotificationService::notifyNewIncident($incident);

        return response()->json([
            'message' => 'Denúncia anónima registada com sucesso. Obrigado pela sua colaboração.',
            'reference_code' => $incident->reference_code,
            'category' => $incident->category ? [
                'id' => $incident->category->id,
                'name' => $incident->category->name,
                'slug' => $incident->category->slug,
            ] : null,
            'category_name' => $incident->category_name,
            'classification' => array_merge($classification->toArray(), [
                'applied_source' => $categorySource,
            ]),
        ], 201);
    }
}
