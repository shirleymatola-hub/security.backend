<?php

namespace Tests\Feature;

use App\Models\PoliceStation;
use App\Models\User;
use App\Services\MapService;
use App\Services\UserOperationalContextService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Phase61cCartographicConsolidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requer PostgreSQL/PostGIS com base descartÃ¡vel.');
        }

        if (DB::getDatabaseName() !== 'smp_55a_descartavel_rw' || getenv('SMP_TEST_DISPOSABLE_DB') !== '1') {
            $this->markTestSkipped('Requer smp_55a_descartavel_rw com SMP_TEST_DISPOSABLE_DB=1.');
        }

        if (!Schema::hasTable('smp_55a_disposable_marker') || (int) DB::table('smp_55a_disposable_marker')->count() !== 1) {
            $this->markTestSkipped('Marcador da base descartÃ¡vel ausente.');
        }

        foreach (['Area de Estudo', 'Area de Actuacao', 'unidades policiais', 'police_stations', 'incidents'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->markTestSkipped("Tabela indispensÃ¡vel indisponÃ­vel: {$table}");
            }
        }
    }

    public function test_stations_layer_exposes_only_four_reference_esquadras_in_study_area(): void
    {
        $features = app(MapService::class)->getStationsGeoJson(null, false, true, [
            'include_postos' => false,
            'include_sernic' => false,
            'operational_only' => true,
            'cartographic' => true,
        ])['features'];

        $esquadras = collect($features)->filter(fn ($f) => ($f['properties']['tipo_subunidade'] ?? null) === 'Esquadra da PRM');
        $ids = $esquadras->pluck('properties.id')->sort()->values()->all();

        $this->assertSame([2, 7, 10, 11], $ids);
        $this->assertCount(4, $esquadras);
        $this->assertFalse($esquadras->contains(fn ($f) => in_array($f['properties']['id'], [1, 6], true)));
    }

    public function test_stations_layer_includes_valid_postos_and_excludes_outside_without_duplicates(): void
    {
        $features = app(MapService::class)->getStationsGeoJson(null, false, true, [
            'include_postos' => true,
            'include_sernic' => false,
            'operational_only' => true,
            'cartographic' => true,
        ])['features'];

        $collection = collect($features);
        $postos = $collection->where('properties.tipo_subunidade', 'Posto Policial da PRM');

        $this->assertTrue($postos->contains(fn ($f) => ($f['properties']['name'] ?? '') !== ''));
        // Postos conhecidos fora da Ã¡rea de estudo nÃ£o devem entrar.
        $this->assertFalse($collection->contains(fn ($f) => str_contains((string)($f['properties']['name'] ?? ''), 'Matola Gare')));
        $this->assertFalse($collection->contains(fn ($f) => str_contains((string)($f['properties']['name'] ?? ''), 'Machava 20')));
        $this->assertFalse($collection->contains(fn ($f) => str_contains((string)($f['properties']['name'] ?? ''), 'Bunhica')));
        $this->assertFalse($collection->contains(fn ($f) => str_contains((string)($f['properties']['name'] ?? ''), 'Trevo')));

        // Sem duplicaÃ§Ã£o confirmada por tipo+coordenada arredondada.
        $keys = $collection->map(function ($f) {
            $p = $f['properties'] ?? [];
            $c = $f['geometry']['coordinates'] ?? [null, null];
            return ($p['tipo_subunidade'] ?? $p['tipo_posto'] ?? '').'|'.round((float)($c[1] ?? 0), 6).'|'.round((float)($c[0] ?? 0), 6);
        });
        $this->assertSame($keys->count(), $keys->unique()->count());
    }

    public function test_operational_context_preserves_mc001_user_and_reports_missing_area_actuacao(): void
    {
        $user = User::query()->find(1);
        $this->assertNotNull($user);
        $this->assertSame(1, (int) $user->police_station_id);

        $ctx = app(UserOperationalContextService::class)->forUser($user);
        // MC-001 estÃ¡ dentro da Ãrea de Estudo mas nÃ£o tem Ãrea de ActuaÃ§Ã£o confirmada.
        $this->assertNotNull($ctx['subunidade']);
        $this->assertSame(1, (int) $ctx['subunidade']['id']);
        $this->assertSame([], $ctx['areas_atuacao']);
        $this->assertFalse($ctx['area_atuacao_confirmada']);
        $this->assertContains('subunidade_sem_area_de_atuacao_confirmada', $ctx['notes']);

        // associaÃ§Ã£o preservada
        $this->assertSame(1, (int) User::query()->find(1)->police_station_id);
    }

    public function test_operational_context_for_station_with_confirmed_area_has_areas(): void
    {
        $user = User::query()->where('police_station_id', 2)->first();
        if (!$user) {
            $this->markTestSkipped('Sem utilizador associado Ã  esquadra 2 na base descartÃ¡vel.');
        }
        $ctx = app(UserOperationalContextService::class)->forUser($user);
        $this->assertNotNull($ctx['subunidade']);
        $this->assertSame(2, (int) $ctx['subunidade']['id']);
        $this->assertNotEmpty($ctx['areas_atuacao']);
        $this->assertTrue($ctx['area_atuacao_confirmada']);
    }

    public function test_map_endpoints_honor_canonical_area_and_keep_private_incidents_protected(): void
    {
        $public = $this->getJson('/api/map/incidents?area_de_estudo=1');
        $public->assertOk();
        $ids = collect($public->json('features'))->pluck('properties.id')->map(fn ($id) => (int) $id)->all();

        $privateIds = DB::table('incidents')->where('is_public', false)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertEmpty(array_intersect($ids, $privateIds));

        $expected = array_map(fn ($row) => (int) $row->id, DB::select('
            SELECT i.id FROM incidents i
            WHERE i.is_public = true AND i.latitude IS NOT NULL AND i.longitude IS NOT NULL
              AND EXISTS (
                  SELECT 1 FROM "Area de Estudo" ae
                  WHERE ae.geom IS NOT NULL AND ST_IsValid(ae.geom) AND ST_SRID(ae.geom) > 0
                    AND ST_Covers(ST_Transform(ae.geom, 4326), ST_SetSRID(ST_MakePoint(i.longitude::double precision, i.latitude::double precision), 4326))
              )
            ORDER BY i.id
        '));
        sort($expected);
        $actual = $ids; sort($actual);
        $this->assertSame($expected, $actual);
    }

    public function test_recent_submitted_incidents_remain_preserved(): void
    {
        $recent = DB::table('incidents')->whereIn('id', [186, 187])->orderBy('id')->get();
        $this->assertCount(2, $recent);
        $this->assertSame([186, 187], $recent->pluck('id')->map(fn ($v)=>(int)$v)->all());
        $this->assertSame([2, 2], $recent->pluck('police_station_id')->map(fn ($v)=>(int)$v)->all());
    }

    public function test_geojson_contract_contains_required_operational_properties(): void
    {
        $payload = app(MapService::class)->getStationsGeoJson(null, false, true, [
            'include_postos' => true,
            'include_sernic' => true,
            'operational_only' => true,
            'cartographic' => true,
        ]);

        $this->assertSame('FeatureCollection', $payload['type']);
        $this->assertNotEmpty($payload['features']);
        $feature = $payload['features'][0];
        $this->assertSame('Feature', $feature['type']);
        $this->assertArrayHasKey('coordinates', $feature['geometry']);
        $this->assertArrayHasKey('name', $feature['properties']);
        $this->assertArrayHasKey('tipo_subunidade', $feature['properties']);
    }
}
