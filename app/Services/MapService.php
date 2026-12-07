<?php

namespace App\Services;

use App\Models\Incident;
use App\Models\PoliceStation;
use App\Models\District;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class MapService
{
    /**
     * Get tile URL for OpenStreetMap
     */
    public function getTileUrl(): string
    {
        return config('map.tile_url');
    }

    /**
     * Get default center coordinates (Matola C)
     */
    public function getDefaultCenter(): array
    {
        return config('map.default_center');
    }

    /**
     * Get incidents as GeoJSON for Leaflet.
     *
     * @param array $options public_only (default true), include_private (default false, ignored without explicit opt-in), viewer_user_id (adds is_assigned_to_me)
     */
    public function getIncidentsGeoJson(
        ?int $stationId = null,
        array $filters = [],
        ?int $assignedTo = null,
        bool $withinAreaDeEstudo = false,
        ?int $areaAtuacaoId = null,
        ?int $areaEstudoId = null,
        ?int $jurisdictionStationId = null,
        array $options = []
    ): array {
        $bounds = config('map.bounds');
        $query = Incident::whereNotNull('latitude')
            ->whereNotNull('longitude');

        $publicOnly = (bool) ($options['public_only'] ?? true);
        $includePrivate = (bool) ($options['include_private'] ?? false);
        if ($publicOnly || !$includePrivate) {
            $query->where('is_public', true);
        }

        $viewerUserId = isset($options['viewer_user_id']) ? (int) $options['viewer_user_id'] : null;

        if ($withinAreaDeEstudo) {
            AreaDeEstudoSpatialFilter::apply($query);
        }

        if ($areaEstudoId !== null) {
            AreaDeEstudoSpatialFilter::applyForArea($query, $areaEstudoId);
        }

        if ($areaAtuacaoId !== null) {
            AreaAtuacaoSpatialFilter::apply($query, $areaAtuacaoId);
        }

        if ($jurisdictionStationId !== null) {
            PoliceJurisdictionSpatialFilter::apply($query, $jurisdictionStationId);
        }

        $hasCanonicalTerritorialFilter = $withinAreaDeEstudo || $areaEstudoId !== null || $areaAtuacaoId !== null || $jurisdictionStationId !== null;
        if (!$hasCanonicalTerritorialFilter && $bounds) {
            $query->whereBetween('latitude', [$bounds['south_west']['lat'], $bounds['north_east']['lat']])
                ->whereBetween('longitude', [$bounds['south_west']['lng'], $bounds['north_east']['lng']]);
        }

        if ($assignedTo) {
            $query->where('assigned_to', $assignedTo);
        } elseif ($stationId) {
            $query->where('police_station_id', $stationId);
        }

        if (!empty($filters['unclassified'])) {
            $query->whereNull('category_id');
        } elseif (!empty($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }

        if (!empty($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['neighborhood'])) {
            $bairro = (string) $filters['neighborhood'];
            $query->where(static function ($builder) use ($bairro): void {
                $builder->where('neighborhood', $bairro)
                    ->orWhereHas('areaEstudo', static function ($areaQuery) use ($bairro): void {
                        $areaQuery->whereRaw('TRIM("Bairro") = ?', [$bairro]);
                    });
            });
        }

        $incidents = $query->with('category:id,name,slug,color,icon')->get();


        $features = $incidents->map(function ($incident) use ($viewerUserId, $publicOnly, $includePrivate) {
            $category = $incident->category;

            $properties = [
                'id' => $incident->id,
                'reference_code' => $incident->reference_code,
                'title' => $incident->title,
                'description' => $incident->description,
                'priority' => $incident->priority,
                'status' => $incident->status,
                'category' => $category?->name ?? 'Por classificar',
                'category_id' => $category?->id,
                'category_slug' => $category?->slug,
                'category_color' => $category?->color ?? '#737780',
                'category_icon' => $category?->icon ?? 'help',
                'address' => $incident->address_detail,
                'neighborhood' => $incident->neighborhood,
                'area_estudo_id' => $incident->area_estudo_id,
                'incident_date' => $incident->incident_date?->format('d/m/Y H:i'),
                'marker_color' => config("map.marker_colors.{$incident->priority}", '#115cb9'),
            ];

            if (!$publicOnly && $includePrivate) {
                $properties['is_public'] = (bool) $incident->is_public;
                $properties['police_station_id'] = $incident->police_station_id;
            }

            if ($viewerUserId !== null) {
                $properties['is_assigned_to_me'] = $incident->assigned_to !== null
                    && (int) $incident->assigned_to === $viewerUserId;
            }

            return [
                'type' => 'Feature',
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [
                        (float) $incident->longitude,
                        (float) $incident->latitude,
                    ],
                ],
                'properties' => $properties,
            ];
        });

        return [
            'type' => 'FeatureCollection',
            'features' => $features->toArray(),
        ];
    }

    /**
     * Get police stations as GeoJSON.
     * Default preserves legacy consumers (active esquadras only).
     * options: include_postos, include_sernic, operational_only, cartographic
     */
    public function getStationsGeoJson(?int $stationId = null, bool $mainOnly = false, bool $withinAreaDeEstudo = false, array $options = []): array
    {
        $includePostos = (bool) ($options['include_postos'] ?? false);
        $includeSernic = (bool) ($options['include_sernic'] ?? false);
        $operationalOnly = (bool) ($options['operational_only'] ?? false);
        $cartographic = (bool) ($options['cartographic'] ?? false);

        $query = PoliceStation::query()
            ->where('is_active', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->with('district:id,name');

        if ($withinAreaDeEstudo || $operationalOnly) {
            AreaDeEstudoSpatialFilter::apply($query);
        }

        if ($stationId) {
            $query->where('id', $stationId);
        }

        $types = ['Esquadra da PRM'];
        if ($includePostos) { $types[] = 'Posto Policial da PRM'; }
        if ($includeSernic) { $types[] = "Investigação Criminal"; }
        $query->whereIn('tipo_posto', $types);

        // Camada operacional/cartográfica: apenas esquadras com responsabilidade
        // territorial confirmada na Área de Actuação (4 de referência).
        $referenceOnly = $mainOnly || $operationalOnly || $cartographic;
        if ($referenceOnly) {
            $responsibleIds = $this->referenceEsquadraStationIds();
            $query->where(function ($q) use ($responsibleIds, $stationId) {
                $q->where('tipo_posto', '!=', 'Esquadra da PRM')
                    ->orWhereIn('id', $responsibleIds ?: [0]);
                // Preserva o contexto operacional do utilizador quando pede a própria subunidade.
                if ($stationId) {
                    $q->orWhere('id', $stationId);
                }
            });
        }

        $stations = $query->get();
        $areaByStation = $this->stationAreaActuacaoMap($stations->pluck('id')->all());

        $features = $stations->map(function ($station) use ($cartographic, $areaByStation) {
            $areas = $areaByStation[(int) $station->id] ?? [];
            $props = $cartographic
                ? $this->cartographicStationProperties($station, $areas)
                : [
                    'id' => $station->id, 'name' => $station->name, 'code' => $station->code,
                    'address' => $station->address, 'phone' => $station->phone, 'email' => $station->email,
                    'district' => $station->district?->name, 'commander' => $station->commander?->name,
                    'tipo_posto' => $station->tipo_posto,
                ];
            return [
                'type' => 'Feature',
                'geometry' => ['type' => 'Point', 'coordinates' => [(float) $station->longitude, (float) $station->latitude]],
                'properties' => $props,
            ];
        })->all();

        if ($includePostos) {
            $features = $this->mergeUnidadePolicialPostos($features, $withinAreaDeEstudo || $operationalOnly, $cartographic);
        }

        return ['type' => 'FeatureCollection', 'features' => array_values($features)];
    }

    private function mergeUnidadePolicialPostos(array $features, bool $withinAreaDeEstudo, bool $cartographic): array
    {
        $seen = [];
        foreach ($features as $f) {
            $p = $f['properties'] ?? [];
            $type = $p['tipo_subunidade'] ?? $p['tipo_posto'] ?? '';
            $coords = $f['geometry']['coordinates'] ?? [null,null];
            $seen[$this->infraDedupKey($type, (float)($coords[1]??0), (float)($coords[0]??0))] = true;
            $seen[$this->infraDedupKey($type, (float)($coords[1]??0), (float)($coords[0]??0), 4)] = true;
        }

        $q = \App\Models\UnidadePolicia::with(['policeStation:id,name,tipo_posto,phone,email,bairro,is_active', 'unidadePolicialBairros.areaDeEstudo']);
        if ($withinAreaDeEstudo) { AreaDeEstudoSpatialFilter::apply($q, 'geom'); }
        foreach ($q->get() as $unit) {
            if ($unit->latitude === null || $unit->longitude === null) continue;
            $tipo = $this->normalizeUnidadeTipo($unit);
            if ($tipo !== 'Posto Policial da PRM') continue; // esquadras/SERNIC already represented from police_stations
            $k6 = $this->infraDedupKey($tipo, (float)$unit->latitude, (float)$unit->longitude);
            $k4 = $this->infraDedupKey($tipo, (float)$unit->latitude, (float)$unit->longitude, 4);
            if (isset($seen[$k6]) || isset($seen[$k4])) continue;
            $seen[$k6] = true; $seen[$k4] = true;

            $physicalBairros = $unit->unidadePolicialBairros->pluck('areaDeEstudo.Bairro')->filter()->values()->all();
            $tutela = $unit->policeStation?->tipo_posto === 'Esquadra da PRM' ? $unit->policeStation?->name : null;
            $props = $cartographic ? [
                'id' => 'unidade-'.$unit->id,
                'source' => 'unidades_policiais',
                'source_id' => $unit->id,
                'name' => $unit->unidade_policial,
                'tipo_subunidade' => $tipo,
                'bairro_localizacao_fisica' => $physicalBairros[0] ?? null,
                'esquadra_tutela_confirmada' => $tutela,
                'police_station_id' => $unit->police_station_id,
                'areas_atuacao' => [],
                'bairros_atuacao' => [],
                'contacto' => $unit->contacto_telefonico ?: ($unit->policeStation?->phone ?: $unit->policeStation?->email),
                'address' => $unit->localizacao_referencia,
                'is_active' => true,
            ] : [
                'id' => 'unidade-'.$unit->id,
                'source' => 'unidades_policiais',
                'name' => $unit->unidade_policial,
                'code' => null,
                'address' => $unit->localizacao_referencia,
                'phone' => $unit->contacto_telefonico,
                'email' => null,
                'district' => null,
                'commander' => null,
                'tipo_posto' => $tipo,
                'police_station_id' => $unit->police_station_id,
                'esquadra_tutela' => $unit->esquadra_tutela,
            ];
            $features[] = [
                'type' => 'Feature',
                'geometry' => ['type' => 'Point', 'coordinates' => [(float)$unit->longitude, (float)$unit->latitude]],
                'properties' => $props,
            ];
        }
        return $features;
    }

    private function normalizeUnidadeTipo(\App\Models\UnidadePolicia $unit): string
    {
        $name = (string) $unit->unidade_policial;
        $psTipo = $unit->policeStation?->tipo_posto;
        if ($psTipo === "Investigação Criminal" || stripos($name, 'sernic') !== false) return "Investigação Criminal";
        $isEsquadra = $psTipo === 'Esquadra da PRM' && $unit->policeStation
            && $unit->policeStation->latitude !== null && $unit->policeStation->longitude !== null
            && round((float)$unit->latitude,6) === round((float)$unit->policeStation->latitude,6)
            && round((float)$unit->longitude,6) === round((float)$unit->policeStation->longitude,6);
        if ($isEsquadra || preg_match('/^\s*esquadra\b/i', $name) === 1) return 'Esquadra da PRM';
        return 'Posto Policial da PRM';
    }

    private function infraDedupKey(string $type, float $lat, float $lng, int $precision = 6): string
    {
        return $type.'|'.round($lat,$precision).'|'.round($lng,$precision);
    }

    /** @return array<int> IDs de esquadras com responsabilidade territorial na Área de Actuação. */
    private function referenceEsquadraStationIds(): array
    {
        return array_values(array_map('intval', DB::table('Area de Actuacao')
            ->whereNotNull('police_station_id')
            ->distinct()
            ->orderBy('police_station_id')
            ->pluck('police_station_id')
            ->all()));
    }

    /** @param array<int> $stationIds @return array<int,array<int,array<string,mixed>>> */
    private function stationAreaActuacaoMap(array $stationIds): array
    {
        if ($stationIds === []) return [];
        $rows = DB::select('SELECT id, "Bairro" AS bairro, police_station_id FROM "Area de Actuacao" WHERE police_station_id IN ('.implode(',', array_fill(0, count($stationIds), '?')).') ORDER BY "Bairro", id', $stationIds);
        $map = [];
        foreach ($rows as $row) { $map[(int) $row->police_station_id][] = ['id' => (int) $row->id, 'bairro' => $row->bairro]; }
        return $map;
    }

    private function cartographicStationProperties(PoliceStation $station, array $areas): array
    {
        $bairros = array_values(array_unique(array_filter(array_map(fn ($a) => $a['bairro'] ?? null, $areas))));
        return [
            'id' => $station->id,
            'name' => $station->name,
            'code' => $station->code,
            'tipo_subunidade' => $station->tipo_posto,
            'bairro_localizacao_fisica' => $station->bairro,
            'esquadra_tutela' => $station->tipo_posto === 'Esquadra da PRM' ? $station->name : null,
            'areas_atuacao' => $areas,
            'bairros_atuacao' => $bairros,
            'contacto' => $station->phone ?: $station->email ?: null,
            'address' => $station->address,
            'district' => $station->district?->name,
            'is_active' => (bool) $station->is_active,
        ];
    }

    /**
     * Get SERNIC unit as GeoJSON. Uses Area de Estudo spatial filter for operational consistency.
     */
    public function getSernicGeoJson(bool $withinAreaDeEstudo = false): array
    {
        $query = PoliceStation::where('is_active', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->where('tipo_posto', "Investigação Criminal")
            ->with('district:id,name');

        if ($withinAreaDeEstudo) {
            AreaDeEstudoSpatialFilter::apply($query);
        } else {
            $query->withinStudyArea();
        }

        $stations = $query->get();
        $features = $stations->map(fn ($station) => [
            'type' => 'Feature',
            'geometry' => ['type' => 'Point', 'coordinates' => [(float) $station->longitude, (float) $station->latitude]],
            'properties' => [
                'id' => $station->id,
                'name' => $station->name,
                'code' => $station->code,
                'tipo_subunidade' => $station->tipo_posto,
                'bairro_localizacao_fisica' => $station->bairro,
                'contacto' => $station->phone ?: $station->email ?: null,
                'address' => $station->address,
                'district' => $station->district?->name,
                'is_active' => (bool) $station->is_active,
            ],
        ]);

        return ['type' => 'FeatureCollection', 'features' => $features->toArray()];
    }
    /**
     * Get heatmap data (lat/lng pairs)
     */
    public function getHeatmapData(?int $stationId = null, bool $withinAreaDeEstudo = false): array
    {
        $bounds = config('map.bounds');
        $query = Incident::whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->where('is_public', true);

        if ($withinAreaDeEstudo) {
            AreaDeEstudoSpatialFilter::apply($query);
        }

        if (!$withinAreaDeEstudo && $bounds) {
            $query->whereBetween('latitude', [$bounds['south_west']['lat'], $bounds['north_east']['lat']])
                ->whereBetween('longitude', [$bounds['south_west']['lng'], $bounds['north_east']['lng']]);
        }

        if ($stationId) {
            $query->where('police_station_id', $stationId);
        }

        return $query->get()
            ->map(fn($incident) => [
                'lat' => (float) $incident->latitude,
                'lng' => (float) $incident->longitude,
                'intensity' => match ($incident->priority) {
                    'urgent' => 1.0,
                    'high' => 0.8,
                    'medium' => 0.5,
                    'low' => 0.3,
                    default => 0.5,
                },
            ])
            ->toArray();
    }

    /**
     * Get district boundary as polygon coordinates
     */
    public function getDistrictBoundary(string $districtName): ?array
    {
        $district = District::where('name', $districtName)->first();

        if ($district && $district->boundary) {
            return json_decode($district->boundary, true);
        }

        return null;
    }

    /**
     * Get all neighborhoods as GeoJSON using PostGIS geometry column
     */
    public function getNeighborhoodsGeoJson(): array
    {
        $rows = DB::select("
            SELECT id, name, ST_AsGeoJSON(geometry) AS geometry
            FROM neighborhoods
            WHERE geometry IS NOT NULL
        ");

        $features = array_map(fn($row) => [
            'type' => 'Feature',
            'id' => $row->id,
            'geometry' => json_decode($row->geometry, true),
            'properties' => [
                'id' => $row->id,
                'name' => $row->name,
            ],
        ], $rows);

        return [
            'type' => 'FeatureCollection',
            'features' => $features,
        ];
    }

    /**
     * Get station coverage buffer (1km) as GeoJSON Feature from the police_station_coverage view
     */
    public function getStationCoverage(int $stationId): ?array
    {
        $rows = DB::select("
            SELECT id, name, code, address,
                   ST_AsGeoJSON(buffer_1km) AS buffer_1km
            FROM police_station_coverage
            WHERE id = ?
        ", [$stationId]);

        if (empty($rows)) {
            return null;
        }

        $row = $rows[0];

        return [
            'type' => 'Feature',
            'geometry' => json_decode($row->buffer_1km, true),
            'properties' => [
                'station_id' => $row->id,
                'station_name' => $row->name,
                'station_code' => $row->code,
                'radius' => '1000m',
            ],
        ];
    }

    /**
     * Get all active stations coverage buffers (1km) as GeoJSON FeatureCollection
     */
    public function getAllStationsCoverage(bool $withinAreaDeEstudo = true): array
    {
        $sql = "SELECT psc.id, psc.name, psc.code, psc.address,
                   ST_AsGeoJSON(psc.buffer_1km) AS buffer_1km
                FROM police_station_coverage psc
                JOIN police_stations ps ON ps.id = psc.id
                WHERE psc.is_active = true
                  AND ps.latitude IS NOT NULL AND ps.longitude IS NOT NULL";
        $bindings = [];

        if ($withinAreaDeEstudo) {
            $sql .= ' AND EXISTS (SELECT 1 FROM "Area de Estudo" ae WHERE ae.geom IS NOT NULL AND ST_IsValid(ae.geom) AND ST_SRID(ae.geom) > 0 AND ST_Covers(ST_Transform(ae.geom, 4326), ST_SetSRID(ST_MakePoint(ps.longitude, ps.latitude), 4326)))';
        }

        $rows = DB::select($sql, $bindings);

        $features = array_map(fn($row) => [
            'type' => 'Feature',
            'geometry' => json_decode($row->buffer_1km, true),
            'properties' => [
                'station_id' => $row->id,
                'station_name' => $row->name,
                'station_code' => $row->code,
                'address' => $row->address,
                'radius' => '1000m',
                'analitica' => true,
            ],
        ], $rows);

        return [
            'type' => 'FeatureCollection',
            'features' => $features,
        ];
    }

    /**
     * Reverse geocode using Nominatim (OpenStreetMap)
     */
    public function reverseGeocode(float $lat, float $lng): ?array
    {
        $cacheKey = 'smp:nominatim:'.hash('sha256', sprintf('%.5f,%.5f', $lat, $lng));
        $missing = '__smp_geocode_miss__';
        $cached = Cache::get($cacheKey, $missing);
        if ($cached !== $missing) {
            return $cached;
        }

        $response = Http::timeout(10)
            ->withHeaders([
                'User-Agent' => config('map.nominatim.user_agent', 'SMP-Matola/1.0'),
                'Accept-Language' => 'pt',
            ])
            ->get('https://nominatim.openstreetmap.org/reverse', [
                'format' => 'jsonv2',
                'lat' => $lat,
                'lon' => $lng,
                'zoom' => 18,
                'addressdetails' => 1,
            ]);

        if (! $response->successful() || ! is_array($response->json())) {
            Cache::put($cacheKey, null, now()->addMinutes(config('map.nominatim.cache_minutes', 60)));

            return null;
        }

        $data = $response->json();
        $result = isset($data['error'])
            ? ['display_name' => null, 'address' => null]
            : [
                'display_name' => $data['display_name'] ?? null,
                'address' => $data['address'] ?? null,
            ];

        Cache::put($cacheKey, $result, now()->addMinutes(config('map.nominatim.cache_minutes', 60)));

        return $result;
    }
}