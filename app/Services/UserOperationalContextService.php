<?php

namespace App\Services;

use App\Models\Incident;
use App\Models\PoliceStation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class UserOperationalContextService
{
    public function forUser($user): array
    {
        $station = null;
        if ($user->police_station_id) {
            $station = PoliceStation::query()
                ->where('is_active', true)
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->with('district:id,name')
                ->where('id', $user->police_station_id)
                ->withinAreaDeEstudo()
                ->first();
        }

        $areaAtuacao = [];
        if ($station) {
            $rows = DB::select('SELECT id, "Bairro" AS bairro FROM "Area de Actuacao" WHERE police_station_id = ? ORDER BY "Bairro", id', [$station->id]);
            foreach ($rows as $r) { $areaAtuacao[] = ['id' => (int)$r->id, 'bairro' => $r->bairro]; }
        }

        $incidentsScope = $this->incidentsScope($user, $station);
        $neighbors = $this->neighborStations($station);
        $hasConfirmedArea = $station ? !empty($areaAtuacao) : false;
        $hierarchy = $this->hierarchyContext($station);

        return [
            'subunidade' => $station ? $this->stationSummary($station) : null,
            'subunidade_policial_utilizador' => $station ? $this->stationSummary($station) : null,
            'esquadra_tutela' => $hierarchy['esquadra_tutela'],
            'postos_subordinados' => $hierarchy['postos_subordinados'],
            'tutela_administrativa_confirmada' => $hierarchy['tutela_administrativa_confirmada'],
            'areas_atuacao' => $areaAtuacao,
            'area_atuacao_confirmada' => $hasConfirmedArea,
            'incidents_no_ambito' => $incidentsScope,
            'subunidades_vizinhas' => $neighbors,
            'map_layers' => [
                'area_estudo' => true,
                'bairros' => true,
                'areas_atuacao' => true,
                'esquadras_postos' => true,
                'sernic' => $user->hasAnyRole(['super_admin','admin','district_commander','sernic_officer']),
                'incidents' => $incidentsScope['can_view'],
                'cobertura_1km_analitica' => true,
            ],
            'notes' => array_values(array_filter([
                'responsabilidade_territorial' => 'Area de Actuacao',
                'cobertura_1km' => 'analitica; nao determina responsabilidade',
                'hierarquia_policial' => 'apenas relacoes confirmadas; sem inferencia geografica',
                !$station && $user->police_station_id
                    ? 'subunidade_sem_area_de_estudo_confirmada'
                    : null,
                $station && !$hasConfirmedArea
                    ? 'subunidade_sem_area_de_atuacao_confirmada'
                    : null,
                $station && $hierarchy['hierarchy_supported'] && !$hierarchy['tutela_administrativa_confirmada']
                    ? 'tutela_administrativa_nao_confirmada'
                    : null,
                !$hierarchy['hierarchy_supported'] ? 'hierarquia_policial_indisponivel_na_base' : null,
            ])),
        ];
    }

    private function hierarchyContext(?PoliceStation $station): array
    {
        $supported = Schema::hasColumn('police_stations', 'parent_station_id');
        if (!$supported || !$station) {
            return [
                'hierarchy_supported' => $supported,
                'esquadra_tutela' => null,
                'postos_subordinados' => [],
                'tutela_administrativa_confirmada' => false,
            ];
        }

        $parent = null;
        if ($station->parent_station_id) {
            $parent = PoliceStation::query()
                ->select('id','name','code','tipo_posto','bairro','latitude','longitude','phone','email','district_id')
                ->with('district:id,name')
                ->find($station->parent_station_id);
        }

        $children = PoliceStation::query()
            ->where('parent_station_id', $station->id)
            ->where('is_active', true)
            ->select('id','name','code','tipo_posto','bairro','latitude','longitude','phone','email','district_id')
            ->with('district:id,name')
            ->orderBy('name')
            ->get();

        return [
            'hierarchy_supported' => true,
            'esquadra_tutela' => $parent ? $this->stationSummary($parent) : null,
            'postos_subordinados' => $children->map(fn ($s) => $this->stationSummary($s))->values()->all(),
            'tutela_administrativa_confirmada' => $parent !== null,
        ];
    }

    private function stationSummary(PoliceStation $station): array
    {
        return [
            'id' => $station->id,
            'name' => $station->name,
            'code' => $station->code,
            'tipo_subunidade' => $station->tipo_posto ?? null,
            'bairro_localizacao_fisica' => $station->bairro ?? null,
            'latitude' => $station->latitude !== null ? (float)$station->latitude : null,
            'longitude' => $station->longitude !== null ? (float)$station->longitude : null,
            'contacto' => $station->phone ?: $station->email ?: null,
            'district' => $station->district?->name,
        ];
    }

    private function incidentsScope($user, ?PoliceStation $station): array
    {
        if ($user->hasAnyRole(['super_admin','admin'])) {
            return ['can_view' => true, 'scope' => 'all', 'total' => Incident::count()];
        }
        if ($user->hasRole('district_commander') && $user->district_id) {
            $ids = PoliceStation::where('district_id', $user->district_id)->withinAreaDeEstudo()->pluck('id');
            return ['can_view' => true, 'scope' => 'district', 'district_id' => $user->district_id, 'total' => Incident::whereIn('police_station_id',$ids)->count()];
        }
        if ($station && $user->hasAnyRole(['manager','police','post_commander','squad_commander'])) {
            return ['can_view' => true, 'scope' => 'station', 'police_station_id' => $station->id, 'total' => Incident::where('police_station_id',$station->id)->count()];
        }
        if ($user->hasRole('sernic_officer')) {
            return ['can_view' => true, 'scope' => 'assigned', 'total' => Incident::where('assigned_to',$user->id)->count()];
        }
        if ($user->hasRole('citizen')) {
            return ['can_view' => true, 'scope' => 'own', 'total' => Incident::where('user_id',$user->id)->count()];
        }
        return ['can_view' => false, 'scope' => 'none', 'total' => 0];
    }

    private function neighborStations(?PoliceStation $station): array
    {
        if (!$station || $station->latitude === null || $station->longitude === null) return [];
        $rows = PoliceStation::query()
            ->where('is_active', true)
            ->where('id', '!=', $station->id)
            ->whereNotNull('latitude')->whereNotNull('longitude')
            ->withinAreaDeEstudo()
            ->select('id','name','tipo_posto','latitude','longitude','bairro','phone','email')
            ->selectRaw('ST_Distance(ST_SetSRID(ST_MakePoint(longitude,latitude),4326)::geography, ST_SetSRID(ST_MakePoint(?,?),4326)::geography) as distance_m', [(float)$station->longitude,(float)$station->latitude])
            ->orderBy('distance_m')->limit(8)->get();
        return $rows->map(fn($s)=>[
            'id'=>$s->id,'name'=>$s->name,'tipo_subunidade'=>$s->tipo_posto,
            'bairro_localizacao_fisica'=>$s->bairro,
            'latitude'=>(float)$s->latitude,'longitude'=>(float)$s->longitude,
            'contacto'=>$s->phone ?: $s->email ?: null,
            'distance_m'=>round((float)$s->distance_m,2),
            'informative_only'=>true,
        ])->values()->all();
    }
}