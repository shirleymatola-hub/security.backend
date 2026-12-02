<?php

namespace App\Services;

use App\Models\Incident;
use App\Models\PoliceStation;
use Illuminate\Support\Facades\DB;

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

        return [
            'subunidade' => $station ? [
                'id' => $station->id,
                'name' => $station->name,
                'code' => $station->code,
                'tipo_subunidade' => $station->tipo_posto,
                'bairro_localizacao_fisica' => $station->bairro,
                'latitude' => $station->latitude !== null ? (float)$station->latitude : null,
                'longitude' => $station->longitude !== null ? (float)$station->longitude : null,
                'contacto' => $station->phone ?: $station->email ?: null,
                'district' => $station->district?->name,
            ] : null,
            'areas_atuacao' => $areaAtuacao,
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
            'notes' => [
                'responsabilidade_territorial' => 'Area de Actuacao',
                'cobertura_1km' => 'analitica; nao determina responsabilidade',
            ],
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