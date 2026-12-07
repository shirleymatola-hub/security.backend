<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Neighborhood;
use App\Services\IncidentService;
use App\Services\MapService;
use App\Services\SuperAdmin\OperationalDataService;
use App\Services\SuperAdmin\PoliceInfrastructureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class CentralMapController extends Controller
{
    public function __construct(
        private OperationalDataService $data,
        private IncidentService $incidents,
        private MapService $map,
        private PoliceInfrastructureService $infrastructure,
    ) {
    }

    /** GET /api/super-admin/map â€” todas as camadas do Mapa Central de SupervisÃ£o. */
    public function index(): JsonResponse
    {
        $errors = [];

        $districts = $this->attempt(fn () => $this->data->districts(), [], 'NÃ£o foi possÃ­vel carregar os distritos.', $errors);
        $stations = $this->attempt(fn () => $this->data->stations(), [], 'NÃ£o foi possÃ­vel carregar os postos policiais.', $errors);

        $neighborhoods = $this->attempt(fn () => Neighborhood::query()
            ->select('id', 'name', 'district_id', 'latitude', 'longitude', 'boundary')
            ->with('district:id,name')
            ->orderBy('name')
            ->get()
            ->map(fn ($n) => [
                'id' => $n->id,
                'name' => $n->name,
                'district_id' => $n->district_id,
                'district_name' => $n->district?->name,
                'latitude' => $n->latitude !== null ? (float) $n->latitude : null,
                'longitude' => $n->longitude !== null ? (float) $n->longitude : null,
                'boundary' => is_string($n->boundary) ? json_decode($n->boundary, true) : $n->boundary,
            ])
            ->all(), [], 'NÃ£o foi possÃ­vel carregar os bairros.', $errors);

        $geoJson = $this->attempt(
            fn () => $this->map->getNeighborhoodsGeoJson(),
            ['type' => 'FeatureCollection', 'features' => []],
            'NÃ£o foi possÃ­vel obter a geometria dos bairros.',
            $errors,
        );

                $incidents = $this->attempt(fn () => array_map(fn ($item) => [
            'id' => $item['id'],
            'reference_code' => $item['reference_code'],
            'title' => $item['title'],
            'status' => $item['status'],
            'priority' => $item['priority'],
            'category' => $item['category']['name'] ?? null,
            'category_color' => $item['category']['color'] ?? null,
            'latitude' => (float) $item['latitude'],
            'longitude' => (float) $item['longitude'],
            'is_public' => (bool) ($item['is_public'] ?? false),
            'police_station_id' => $item['police_station_id'] ?? null,
            'area_estudo_id' => $item['area_estudo_id'] ?? null,
        ], $this->incidents->getMapData(withinStudyArea: true)), [], 'Nao foi possivel carregar as ocorrencias.', $errors);

        $heatmap = $this->attempt(fn () => $this->incidents->getHeatmapData(withinStudyArea: true), [], 'NÃ£o foi possÃ­vel carregar o mapa de calor.', $errors);

        return response()->json([
            'districts' => $districts,
            'stations' => $stations,
            'neighborhoods' => $neighborhoods,
            'neighborhoods_geojson' => $geoJson,
            'incidents' => $incidents,
            'heatmap' => $heatmap,
            'errors' => array_values(array_unique($errors)),
        ]);
    }

    /** GET /api/super-admin/map/incidents - GeoJSON autenticado (super_admin), inclui privadas, Area de Estudo por defeito. */
    public function incidents(\Illuminate\Http\Request $request): JsonResponse
    {
        $filters = $request->only(['category_id', 'priority', 'status', 'neighborhood', 'unclassified']);
        $geoJson = $this->map->getIncidentsGeoJson(
            null,
            $filters,
            null,
            $request->boolean('area_de_estudo', true),
            $request->filled('area_de_atuacao') ? $request->integer('area_de_atuacao') : null,
            $request->filled('area_de_estudo_id') ? $request->integer('area_de_estudo_id') : null,
            $request->filled('jurisdiction_station_id') ? $request->integer('jurisdiction_station_id') : null,
            [
                'public_only' => false,
                'include_private' => true,
            ]
        );
        return response()->json($geoJson);
    }

    /** GET /api/super-admin/map/infraestruturas â€” infra-estruturas policiais da Ãrea de Estudo. */
    public function infraestruturas(): JsonResponse
    {
        $errors = [];
        $collection = $this->attempt(
            fn () => $this->infrastructure->features(true),
            ['type' => 'FeatureCollection', 'features' => [], 'metadata' => []],
            'NÃ£o foi possÃ­vel carregar as infra-estruturas policiais.',
            $errors,
        );

        return response()->json($collection + ['errors' => array_values(array_unique($errors))]);
    }

    /** Executa uma consulta; em caso de erro devolve o valor por omissÃ£o e regista a mensagem. */
    private function attempt(callable $callback, mixed $default, string $message, array &$errors): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            Log::error('Super Admin (mapa): '.$message, ['error' => $e->getMessage()]);
            $errors[] = $message;

            return $default;
        }
    }
}

