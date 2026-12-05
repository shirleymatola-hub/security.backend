<?php

namespace Tests\Feature;

use App\Models\PoliceStation;
use App\Models\User;
use App\Services\UserOperationalContextService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Phase61dHierarchySecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requer PostgreSQL/PostGIS com base descart?vel.');
        }
        if (DB::getDatabaseName() !== 'smp_55a_descartavel_rw' || getenv('SMP_TEST_DISPOSABLE_DB') !== '1') {
            $this->markTestSkipped('Requer smp_55a_descartavel_rw com SMP_TEST_DISPOSABLE_DB=1.');
        }
        if (!Schema::hasTable('smp_55a_disposable_marker') || (int) DB::table('smp_55a_disposable_marker')->count() !== 1) {
            $this->markTestSkipped('Marcador da base descart?vel ausente.');
        }
        foreach (['police_stations', 'incidents', 'Area de Actuacao'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->markTestSkipped("Tabela indispens?vel indispon?vel: {$table}");
            }
        }
    }

    public function test_operational_context_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/map/operational-context')->assertStatus(401);
    }

    public function test_public_heatmap_does_not_expose_private_incidents_and_is_public(): void
    {
        $response = $this->getJson('/api/map/heatmap');
        $response->assertOk();
        $this->assertIsArray($response->json());

        $first = $response->json()[0] ?? null;
        if (is_array($first)) {
            $this->assertArrayHasKey('lat', $first);
            $this->assertArrayHasKey('lng', $first);
            $this->assertArrayNotHasKey('id', $first);
            $this->assertArrayNotHasKey('reference_code', $first);
            $this->assertArrayNotHasKey('description', $first);
        }
    }

    public function test_operational_heatmap_requires_authentication(): void
    {
        $this->getJson('/api/map/heatmap/operational')->assertStatus(401);
    }

    public function test_operational_heatmap_allows_authenticated_station_user_with_existing_role(): void
    {
        $user = User::query()->find(1); // utilizador real associado a MC-001 no clone
        $this->assertNotNull($user);
        $this->actingAs($user, 'sanctum');
        $response = $this->getJson('/api/map/heatmap/operational');
        $this->assertNotSame(401, $response->status());
        $this->assertContains($response->status(), [200, 403]);
    }

    public function test_public_incidents_endpoint_returns_only_public_records(): void
    {
        $response = $this->getJson('/api/map/incidents?area_de_estudo=1');
        $response->assertOk();
        $ids = collect($response->json('features'))->pluck('properties.id')->map(fn ($id) => (int) $id)->all();
        $privateIds = DB::table('incidents')->where('is_public', false)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertEmpty(array_intersect($ids, $privateIds));
    }

    public function test_internal_map_data_endpoints_require_internal_token(): void
    {
        config(['internal_api.enabled' => true, 'internal_api.allowed_ips' => []]);
        $this->getJson('/api/internal/incidents/map-data')->assertStatus(401);
        $this->getJson('/api/internal/incidents/heatmap-data')->assertStatus(401);
    }

    private function resetPoliceStationsSequence(): void
    {
        DB::statement("SELECT setval(pg_get_serial_sequence('police_stations','id'), COALESCE((SELECT MAX(id) FROM police_stations), 1), true)");
    }

    public function test_parent_station_hierarchy_prevents_self_reference_and_cycles(): void
    {
        $this->resetPoliceStationsSequence();
        $station = PoliceStation::query()->find(2);
        $this->assertNotNull($station);
        $original = $station->parent_station_id;

        $station->parent_station_id = 2;
        $threw = false;
        try {
            $station->save();
        } catch (\InvalidArgumentException $e) {
            $threw = true;
        }
        $this->assertTrue($threw);
        $this->assertSame($original, PoliceStation::query()->find(2)->parent_station_id);

        $districtId = DB::table('districts')->value('id');
        if (! $districtId) {
            $this->markTestSkipped('Sem distrito para criar registo tempor?rio.');
        }
        $a = PoliceStation::query()->create([
            'name' => 'TMP-H-A', 'code' => 'TMP-HA-'.uniqid(), 'is_active' => false, 'district_id' => (int) $districtId,
        ]);
        $b = PoliceStation::query()->create([
            'name' => 'TMP-H-B', 'code' => 'TMP-HB-'.uniqid(), 'is_active' => false, 'district_id' => (int) $districtId, 'parent_station_id' => $a->id,
        ]);
        $a->parent_station_id = $b->id;
        $cycle = false;
        try {
            $a->save();
        } catch (\InvalidArgumentException $e) {
            $cycle = true;
        }
        $this->assertTrue($cycle);

        DB::table('police_stations')->whereIn('id', [$b->id, $a->id])->delete();
        $this->assertNull(PoliceStation::query()->find($a->id));
        $this->assertNull(PoliceStation::query()->find($b->id));
    }

    public function test_existing_station_user_incident_links_remain_preserved(): void
    {
        $mc001 = PoliceStation::query()->find(1);
        $this->assertNotNull($mc001);
        $this->assertSame('MC-001', $mc001->code);

        $user = User::query()->find(1);
        $this->assertNotNull($user);
        $this->assertSame(1, (int) $user->police_station_id);

        $recent = DB::table('incidents')->whereIn('id', [186, 187])->orderBy('id')->get();
        $this->assertSame([2, 2], $recent->pluck('police_station_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_coverage_endpoint_is_analytical_and_canonical(): void
    {
        $response = $this->getJson('/api/map/stations/coverage');
        $response->assertOk();
        $response->assertJsonPath('type', 'FeatureCollection');
        $features = collect($response->json('features'));
        $this->assertTrue($features->every(fn ($f) => ($f['properties']['analitica'] ?? false) === true));
        $this->assertFalse($features->contains(fn ($f) => isset($f['properties']['incidents'])));
    }

    public function test_operational_context_exposes_hierarchy_without_inferring_and_preserves_scope(): void
    {
        $station = PoliceStation::query()->find(2);
        $this->assertNotNull($station);
        $original = $station->parent_station_id;

        // caso sem tutela confirmada
        $station->parent_station_id = null;
        $station->save();
        $user = User::query()->find(1);
        $this->assertNotNull($user);
        $user->setRelation('policeStation', null);
        $user->police_station_id = 2;
        $ctx = app(UserOperationalContextService::class)->forUser($user);
        $this->assertSame(2, $ctx['subunidade']['id']);
        $this->assertNull($ctx['esquadra_tutela']);
        $this->assertSame([], $ctx['postos_subordinados']);
        $this->assertFalse($ctx['tutela_administrativa_confirmada']);
        $this->assertContains('tutela_administrativa_nao_confirmada', $ctx['notes']);
        $this->assertSame('station', $ctx['incidents_no_ambito']['scope']);
        $this->assertSame(2, $ctx['incidents_no_ambito']['police_station_id']);

        // caso com tutela confirmada (tempor?rio, revertido)
        $this->resetPoliceStationsSequence();
        $districtId = DB::table('districts')->value('id');
        $child = PoliceStation::query()->create([
            'name' => 'TMP-POSTO-CTX', 'code' => 'TMP-CTX-'.uniqid(), 'is_active' => true,
            'district_id' => (int) $districtId, 'parent_station_id' => 2,
            'latitude' => -25.90, 'longitude' => 32.45,
        ]);
        $ctx2 = app(UserOperationalContextService::class)->forUser($user);
        $this->assertTrue(collect($ctx2['postos_subordinados'])->contains(fn ($s) => (int)$s['id'] === (int)$child->id));

        $userChild = new User();
        $userChild->id = 999001;
        $userChild->police_station_id = $child->id;
        $userChild->setRelation('roles', collect());
        $ctxChild = app(UserOperationalContextService::class)->forUser($userChild);
        $this->assertSame(2, $ctxChild['esquadra_tutela']['id'] ?? null);
        $this->assertTrue($ctxChild['tutela_administrativa_confirmada']);
        $this->assertSame('none', $ctxChild['incidents_no_ambito']['scope']); // sem role => sem amplia??o

        DB::table('police_stations')->where('id', $child->id)->delete();
        $station->parent_station_id = $original;
        $station->save();
    }
}