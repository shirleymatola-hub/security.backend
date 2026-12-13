<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\User;
use App\Services\MapService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase63aIncidentManagementSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requer PostgreSQL/PostGIS com base descartavel.');
        }
        if (DB::getDatabaseName() !== 'smp_55a_descartavel_rw' || getenv('SMP_TEST_DISPOSABLE_DB') !== '1') {
            $this->markTestSkipped('Requer smp_55a_descartavel_rw com SMP_TEST_DISPOSABLE_DB=1.');
        }
        if (!Schema::hasTable('smp_55a_disposable_marker') || (int) DB::table('smp_55a_disposable_marker')->count() !== 1) {
            $this->markTestSkipped('Marcador da base descartavel ausente.');
        }
    }

    private function ensureRole(string $name): Role
    {
        return Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    private function makeUser(string $role, array $attrs = []): User
    {
        $this->ensureRole($role);
        $user = User::create(array_merge([
            'name' => ucfirst($role) . ' Test',
            'email' => uniqid($role . '_', true) . '@example.test',
            'password' => Hash::make('password123'),
            'status' => 'active',
        ], $attrs));
        $user->assignRole($role);
        return $user;
    }

    private function makeIncident(array $attrs = []): Incident
    {
        return Incident::create(array_merge([
            'reference_code' => 'TST-' . uniqid(),
            'title' => 'Teste',
            'description' => 'Descricao teste',
            'priority' => 'medium',
            'status' => 'pending',
            'is_public' => false,
            'is_anonymous' => false,
        ], $attrs));
    }

    private function cleanupIds(array $userIds, array $incidentIds, array $extraStationIds = [], array $extraDistrictIds = []): void
    {
        DB::table('incident_events')->whereIn('incident_id', $incidentIds)->delete();
        DB::table('incident_updates')->whereIn('incident_id', $incidentIds)->delete();
        DB::table('incident_attachments')->whereIn('incident_id', $incidentIds)->delete();
        DB::table('notifications')->whereIn('notifiable_id', $userIds)->where('notifiable_type', User::class)->delete();
        DB::table('incidents')->whereIn('id', $incidentIds)->delete();
        DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $userIds)->delete();
        DB::table('users')->whereIn('id', $userIds)->delete();
        if ($extraStationIds !== []) {
            DB::table('police_stations')->whereIn('id', $extraStationIds)->delete();
        }
        if ($extraDistrictIds !== []) {
            DB::table('districts')->whereIn('id', $extraDistrictIds)->delete();
        }
    }

    private function stationIdsForTest(): array
    {
        $a = DB::table('police_stations')->where('name', '1a Esquadra PRM Matola')->first();
        if (!$a) {
            $a = DB::table('police_stations')->whereNotNull('district_id')->orderBy('id')->first();
        }
        $b = DB::table('police_stations')
            ->where('id', '!=', $a->id)
            ->whereNotNull('district_id')
            ->where('district_id', '!=', $a->district_id)
            ->orderBy('id')
            ->first();
        if (!$b) {
            $b = DB::table('police_stations')->where('id', '!=', $a->id)->whereNotNull('district_id')->orderBy('id')->first();
        }
        return [(int) $a->id, (int) ($b->id ?? 0), (int) ($a->district_id ?? 0), (int) ($b->district_id ?? 0)];
    }

    public function test_assign_rejects_invalid_inactive_wrong_station_and_accepts_valid_same_station_police(): void
    {
        [$stationA, $stationB] = array_slice($this->stationIdsForTest(), 0, 2);
        $manager = $this->makeUser('manager', ['police_station_id' => $stationA]);
        $policeOk = $this->makeUser('police', ['police_station_id' => $stationA]);
        $policeOther = $this->makeUser('police', ['police_station_id' => $stationB]);
        $policeInactive = $this->makeUser('police', ['police_station_id' => $stationA, 'status' => 'inactive']);
        $notPolice = $this->makeUser('manager', ['police_station_id' => $stationA]);
        $incident = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'pending']);
        $userIds = [$manager->id, $policeOk->id, $policeOther->id, $policeInactive->id, $notPolice->id];
        $incidentIds = [$incident->id];

        try {
            $this->actingAs($manager, 'sanctum');

            $this->postJson("/api/manager/incidents/{$incident->id}/assign", ['assigned_to' => $notPolice->id])
                ->assertStatus(422)->assertJsonValidationErrors(['assigned_to']);

            $this->postJson("/api/manager/incidents/{$incident->id}/assign", ['assigned_to' => $policeInactive->id])
                ->assertStatus(422)->assertJsonValidationErrors(['assigned_to']);

            $this->postJson("/api/manager/incidents/{$incident->id}/assign", ['assigned_to' => $policeOther->id])
                ->assertStatus(422)->assertJsonValidationErrors(['assigned_to']);

            $resp = $this->postJson("/api/manager/incidents/{$incident->id}/assign", ['assigned_to' => $policeOk->id, 'observation' => 'Atribuir']);
            $resp->assertOk();

            $incident->refresh();
            $this->assertSame($policeOk->id, $incident->assigned_to);
            $this->assertSame('investigating', $incident->status);
            $this->assertDatabaseHas('incident_events', ['incident_id' => $incident->id, 'type' => 'assigned']);
            $this->assertDatabaseHas('incident_updates', ['incident_id' => $incident->id, 'user_id' => $manager->id]);
        } finally {
            $this->cleanupIds($userIds, $incidentIds);
        }
    }

    public function test_assign_rejects_resolved_incident_without_reopen_and_preserves_record(): void
    {
        [$stationA] = array_slice($this->stationIdsForTest(), 0, 1);
        $manager = $this->makeUser('manager', ['police_station_id' => $stationA]);
        $policeOk = $this->makeUser('police', ['police_station_id' => $stationA]);
        $incident = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'resolved', 'resolved_at' => now()]);

        try {
            $this->actingAs($manager, 'sanctum');
            $this->postJson("/api/manager/incidents/{$incident->id}/assign", ['assigned_to' => $policeOk->id])
                ->assertStatus(422);

            $incident->refresh();
            $this->assertSame('resolved', $incident->status);
            $this->assertNull($incident->assigned_to);
            $this->assertNotNull($incident->resolved_at);
        } finally {
            $this->cleanupIds([$manager->id, $policeOk->id], [$incident->id]);
        }
    }

    public function test_district_commander_cannot_assign_agent_outside_district_scope(): void
    {
        $districtA = (int) DB::table('districts')->insertGetId([
            'name' => 'Distrito 63A A ' . uniqid(),
            'province' => 'Maputo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $districtB = (int) DB::table('districts')->insertGetId([
            'name' => 'Distrito 63A B ' . uniqid(),
            'province' => 'Maputo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $stationA = (int) DB::table('police_stations')->insertGetId([
            'name' => 'Esquadra 63A A ' . uniqid(),
            'code' => 'A63-' . uniqid(),
            'district_id' => $districtA,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $stationB = (int) DB::table('police_stations')->insertGetId([
            'name' => 'Esquadra 63A B ' . uniqid(),
            'code' => 'B63-' . uniqid(),
            'district_id' => $districtB,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $commander = $this->makeUser('district_commander', ['district_id' => $districtA]);
        $policeA = $this->makeUser('police', ['police_station_id' => $stationA]);
        $policeB = $this->makeUser('police', ['police_station_id' => $stationB]);
        $incidentA = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'pending']);
        $incidentB = $this->makeIncident(['police_station_id' => $stationB, 'status' => 'pending']);

        try {
            $this->actingAs($commander, 'sanctum');

            $this->postJson("/api/district-commander/incidents/{$incidentB->id}/assign", ['assigned_to' => $policeB->id])
                ->assertStatus(403);
            $incidentB->refresh();
            $this->assertNull($incidentB->assigned_to);

            $this->postJson("/api/district-commander/incidents/{$incidentA->id}/assign", ['assigned_to' => $policeA->id])
                ->assertOk();
            $incidentA->refresh();
            $this->assertSame($policeA->id, $incidentA->assigned_to);
        } finally {
            $this->cleanupIds(
                [$commander->id, $policeA->id, $policeB->id],
                [$incidentA->id, $incidentB->id],
                [$stationA, $stationB],
                [$districtA, $districtB]
            );
        }
    }

    public function test_police_role_cannot_assign_even_in_same_station(): void
    {
        [$stationA] = array_slice($this->stationIdsForTest(), 0, 1);
        $policeActor = $this->makeUser('police', ['police_station_id' => $stationA]);
        $target = $this->makeUser('police', ['police_station_id' => $stationA]);
        $incident = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'pending', 'assigned_to' => $policeActor->id]);

        try {
            $this->actingAs($policeActor, 'sanctum');
            $this->postJson("/api/police/incidents/{$incident->id}/assign", ['assigned_to' => $target->id])
                ->assertStatus(403);
        } finally {
            $this->cleanupIds([$policeActor->id, $target->id], [$incident->id]);
        }
    }

    public function test_forward_to_sernic_requires_sernic_role_active_and_records_event(): void
    {
        [$stationA] = array_slice($this->stationIdsForTest(), 0, 1);
        $manager = $this->makeUser('manager', ['police_station_id' => $stationA]);
        $police = $this->makeUser('police', ['police_station_id' => $stationA]);
        $sernic = $this->makeUser('sernic_officer');
        $incident = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'pending']);

        try {
            $this->actingAs($manager, 'sanctum');
            $this->postJson("/api/manager/incidents/{$incident->id}/forward-sernic", [
                'assigned_to' => $police->id,
                'reason' => 'Motivo valido',
                'priority' => 'high',
            ])->assertStatus(422);

            $this->postJson("/api/manager/incidents/{$incident->id}/forward-sernic", [
                'assigned_to' => $sernic->id,
                'reason' => 'Suspeita criminal',
                'priority' => 'high',
            ])->assertOk();

            $incident->refresh();
            $this->assertSame($sernic->id, $incident->assigned_to);
            $this->assertSame('investigating', $incident->status);
            $this->assertDatabaseHas('incident_events', ['incident_id' => $incident->id, 'type' => 'forwarded_to_sernic']);
        } finally {
            $this->cleanupIds([$manager->id, $police->id, $sernic->id], [$incident->id]);
        }
    }

    public function test_sernic_can_only_view_assigned_incident_and_not_unrelated_one(): void
    {
        [$stationA] = array_slice($this->stationIdsForTest(), 0, 1);
        $sernic = $this->makeUser('sernic_officer');
        $assigned = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'investigating', 'assigned_to' => $sernic->id]);
        $other = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'investigating', 'assigned_to' => null]);

        try {
            $this->actingAs($sernic, 'sanctum');
            $this->getJson("/api/sernic/incidents/{$assigned->id}")->assertOk();
            $this->getJson("/api/sernic/incidents/{$other->id}")->assertStatus(403);
        } finally {
            $this->cleanupIds([$sernic->id], [$assigned->id, $other->id]);
        }
    }

    public function test_map_geojson_is_assigned_to_me_only_for_authenticated_viewer_and_admin_private_map_is_protected(): void
    {
        [$stationA] = array_slice($this->stationIdsForTest(), 0, 1);
        $police = $this->makeUser('police', ['police_station_id' => $stationA]);
        $incident = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'pending', 'assigned_to' => $police->id, 'latitude' => -25.9, 'longitude' => 32.5, 'is_public' => false]);

        try {
            $service = app(MapService::class);
            $guestFeatures = collect($service->getIncidentsGeoJson($stationA, [], null, false)['features'] ?? []);
            $authFeatures = collect($service->getIncidentsGeoJson($stationA, [], null, false, null, null, null, ['public_only' => false, 'include_private' => true, 'viewer_user_id' => $police->id])['features'] ?? []);

            $guest = $guestFeatures->firstWhere('properties.id', $incident->id);
            $auth = $authFeatures->firstWhere('properties.id', $incident->id);
            $this->assertNull($guest, 'Private incident must not appear in public/station-public geojson');
            $this->assertNotNull($auth);
            $this->assertTrue($auth['properties']['is_assigned_to_me']);

            $this->getJson('/api/admin/incidents-map')->assertStatus(401);
            $this->actingAs($police, 'sanctum');
            $this->getJson('/api/admin/incidents-map')->assertStatus(403);
        } finally {
            $this->cleanupIds([$police->id], [$incident->id]);
        }
    }

    public function test_admin_and_super_admin_maps_include_private_but_public_map_excludes_it(): void
    {
        [$stationA] = array_slice($this->stationIdsForTest(), 0, 1);
        $admin = $this->makeUser('admin');
        $private = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'pending', 'latitude' => -25.91, 'longitude' => 32.51, 'is_public' => false, 'area_estudo_id' => 1]);

        try {
            $this->actingAs($admin, 'sanctum');
            $adminResp = $this->getJson('/api/admin/incidents-map?area_de_estudo=0')->assertOk();
            $ids = collect($adminResp->json('features'))->pluck('properties.id')->map(fn($v)=>(int)$v)->all();
            $this->assertContains($private->id, $ids);

            $publicResp = $this->getJson('/api/map/incidents?area_de_estudo=1')->assertOk();
            $publicIds = collect($publicResp->json('features'))->pluck('properties.id')->map(fn($v)=>(int)$v)->all();
            $this->assertNotContains($private->id, $publicIds);

            $this->getJson('/api/super-admin/map/incidents')->assertStatus(401);
        } finally {
            $this->cleanupIds([$admin->id], [$private->id]);
        }
    }

    public function test_update_resolved_at_consistency_and_no_silent_reopen(): void
    {
        [$stationA] = array_slice($this->stationIdsForTest(), 0, 1);
        $manager = $this->makeUser('manager', ['police_station_id' => $stationA]);
        $incident = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'pending']);

        try {
            $this->actingAs($manager, 'sanctum');
            $this->putJson("/api/manager/incidents/{$incident->id}", [
                'status' => 'resolved', 'priority' => 'medium', 'observation' => 'Resolvido'
            ])->assertOk();
            $incident->refresh();
            $this->assertSame('resolved', $incident->status);
            $this->assertNotNull($incident->resolved_at);

            $this->putJson("/api/manager/incidents/{$incident->id}", [
                'status' => 'pending', 'priority' => 'medium', 'observation' => 'Reabrir'
            ])->assertStatus(422);
            $incident->refresh();
            $this->assertSame('resolved', $incident->status);
            $this->assertNotNull($incident->resolved_at);
        } finally {
            $this->cleanupIds([$manager->id], [$incident->id]);
        }
    }

    public function test_attachment_requires_authorized_incident_view(): void
    {
        [$stationA, $stationB] = array_slice($this->stationIdsForTest(), 0, 2);
        $owner = $this->makeUser('manager', ['police_station_id' => $stationA]);
        $other = $this->makeUser('manager', ['police_station_id' => $stationB]);
        $incident = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'pending']);
        $attachmentId = DB::table('incident_attachments')->insertGetId([
            'incident_id' => $incident->id,
            'file_path' => 'incidents/test-missing.jpg',
            'file_type' => 'photo',
            'original_name' => 'test-missing.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 123,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->actingAs($other, 'sanctum');
            $this->getJson("/api/incidents/{$incident->id}/attachments/{$attachmentId}")->assertStatus(403);

            $this->actingAs($owner, 'sanctum');
            $this->getJson("/api/incidents/{$incident->id}/attachments/{$attachmentId}")->assertStatus(404);
        } finally {
            $this->cleanupIds([$owner->id, $other->id], [$incident->id]);
        }
    }

    public function test_existing_anonymous_cases_are_preserved(): void
    {
        $anon = DB::table('incidents')->where('reference_code', 'ANON-6B0EFD58589F5')->first();
        $mc = DB::table('incidents')->where('reference_code', 'MC-2026-0061')->first();
        $this->assertNotNull($anon);
        $this->assertNotNull($mc);
        $this->assertTrue((bool)$anon->is_public);
        $this->assertTrue((bool)$anon->is_anonymous);
        $this->assertTrue((bool)$mc->is_public);
        $this->assertTrue((bool)$mc->is_anonymous);
        $this->assertNotNull($mc->reported_by);
    }

    public function test_police_show_returns_assigned_incident_and_denies_out_of_scope_incident(): void
    {
        [$stationA, $stationB] = array_slice($this->stationIdsForTest(), 0, 2);
        $police = $this->makeUser('police', ['police_station_id' => $stationA]);
        $assigned = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'investigating', 'assigned_to' => $police->id, 'latitude' => -25.9, 'longitude' => 32.5]);
        $otherStation = $this->makeIncident(['police_station_id' => $stationB, 'status' => 'pending', 'latitude' => -25.9, 'longitude' => 32.5]);

        try {
            $this->actingAs($police, 'sanctum');
            $resp = $this->getJson("/api/police/incidents/{$assigned->id}")->assertOk();
            $resp->assertJsonPath('incident.id', $assigned->id);
            $resp->assertJsonStructure(['incident' => ['id', 'reference_code', 'status', 'category', 'reporter', 'assignee', 'updates', 'attachments', 'police_station'], 'officers']);
            $this->assertIsArray($resp->json('officers'));
            $this->assertArrayNotHasKey('password', $resp->json('incident.reporter') ?? []);
            $this->assertArrayNotHasKey('remember_token', $resp->json('incident.reporter') ?? []);

            $this->getJson("/api/police/incidents/{$otherStation->id}")->assertStatus(403);
        } finally {
            $this->cleanupIds([$police->id], [$assigned->id, $otherStation->id]);
        }
    }

    public function test_district_commander_show_allows_in_scope_and_denies_out_of_scope(): void
    {
        $districtA = (int) DB::table('districts')->insertGetId([
            'name' => 'Distrito 63A Show A ' . uniqid(),
            'province' => 'Maputo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $districtB = (int) DB::table('districts')->insertGetId([
            'name' => 'Distrito 63A Show B ' . uniqid(),
            'province' => 'Maputo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $stationA = (int) DB::table('police_stations')->insertGetId([
            'name' => 'Esquadra 63A Show A ' . uniqid(),
            'code' => 'AS63-' . uniqid(),
            'district_id' => $districtA,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $stationB = (int) DB::table('police_stations')->insertGetId([
            'name' => 'Esquadra 63A Show B ' . uniqid(),
            'code' => 'BS63-' . uniqid(),
            'district_id' => $districtB,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $commander = $this->makeUser('district_commander', ['district_id' => $districtA]);
        $incidentA = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'pending', 'latitude' => -25.9, 'longitude' => 32.5]);
        $incidentB = $this->makeIncident(['police_station_id' => $stationB, 'status' => 'pending', 'latitude' => -25.9, 'longitude' => 32.5]);

        try {
            $this->actingAs($commander, 'sanctum');
            $resp = $this->getJson("/api/district-commander/incidents/{$incidentA->id}")->assertOk();
            $resp->assertJsonPath('incident.id', $incidentA->id);
            $resp->assertJsonStructure(['incident' => ['id', 'reference_code', 'status'], 'spatial', 'officers']);
            $this->assertIsArray($resp->json('officers'));

            $this->getJson("/api/district-commander/incidents/{$incidentB->id}")->assertStatus(403);
        } finally {
            $this->cleanupIds([$commander->id], [$incidentA->id, $incidentB->id], [$stationA, $stationB], [$districtA, $districtB]);
        }
    }
}
