<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\SuperAdminUser;
use App\Models\User;
use App\Services\MapService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * FASE 6.3C — consolidação da segurança e validação integrada do fluxo.
 *
 * Executa exclusivamente na base descartável smp_55a_descartavel_rw, com
 * SMP_TEST_DISPOSABLE_DB=1 e marcador de segurança. Nunca toca em smp_test.
 */
class Phase63cIncidentFlowSecurityTest extends TestCase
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
        $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => $name, 'guard_name' => 'sanctum']);

        return $role;
    }

    private function makeUser(string $role, array $attrs = []): User
    {
        $webRole = $this->ensureRole($role);
        $sanctumRole = Role::findByName($role, 'sanctum');

        $user = User::create(array_merge([
            'name' => ucfirst($role) . ' Test',
            'email' => uniqid($role . '_', true) . '@example.test',
            'password' => Hash::make('password123'),
            'status' => 'active',
        ], $attrs));
        $user->assignRole($webRole);
        $user->assignRole($sanctumRole);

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

    private function firstStation(): int
    {
        return (int) DB::table('police_stations')->whereNotNull('district_id')->orderBy('id')->value('id');
    }

    private function pointInsideStudyArea(): ?array
    {
        $row = DB::selectOne('
            SELECT ST_Y(ST_Transform(ST_PointOnSurface(geom), 4326)) AS lat,
                   ST_X(ST_Transform(ST_PointOnSurface(geom), 4326)) AS lng
            FROM "Area de Estudo"
            WHERE geom IS NOT NULL AND ST_IsValid(geom) AND ST_SRID(geom) > 0
            LIMIT 1
        ');

        if ($row === null || $row->lat === null || $row->lng === null) {
            return null;
        }

        return ['lat' => (float) $row->lat, 'lng' => (float) $row->lng];
    }

    private function cleanupIds(array $userIds, array $incidentIds, array $superAdminIds = [], array $extraStationIds = [], array $extraDistrictIds = []): void
    {
        DB::table('incident_events')->whereIn('incident_id', $incidentIds)->delete();
        DB::table('incident_updates')->whereIn('incident_id', $incidentIds)->delete();
        DB::table('incident_attachments')->whereIn('incident_id', $incidentIds)->delete();
        DB::table('notifications')->whereIn('notifiable_id', $userIds)->where('notifiable_type', User::class)->delete();
        DB::table('super_admin_audit_logs')->whereIn('super_admin_user_id', $superAdminIds)->delete();
        DB::table('incidents')->whereIn('id', $incidentIds)->delete();
        DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $userIds)->delete();
        DB::table('users')->whereIn('id', $userIds)->delete();
        if ($superAdminIds !== []) {
            DB::table('super_admin_users')->whereIn('id', $superAdminIds)->delete();
        }
        if ($extraStationIds !== []) {
            DB::table('police_stations')->whereIn('id', $extraStationIds)->delete();
        }
        if ($extraDistrictIds !== []) {
            DB::table('districts')->whereIn('id', $extraDistrictIds)->delete();
        }
    }

    private function insertAttachment(int $incidentId, string $path, string $name = 'anexo.jpg'): int
    {
        return (int) DB::table('incident_attachments')->insertGetId([
            'incident_id' => $incidentId,
            'file_path' => $path,
            'file_type' => 'photo',
            'original_name' => $name,
            'mime_type' => 'image/jpeg',
            'size' => 123,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ---------------------------------------------------------------------
    // 3. Protecção das informações devolvidas ao cidadão
    // ---------------------------------------------------------------------

    public function test_citizen_payload_hides_internal_fields_even_when_anonymous_with_reporter(): void
    {
        $station = $this->firstStation();
        $citizen = $this->makeUser('citizen');
        $police = $this->makeUser('police', ['police_station_id' => $station]);
        $incident = $this->makeIncident([
            'reported_by' => $citizen->id,
            'assigned_to' => $police->id,
            'police_station_id' => $station,
            'status' => 'investigating',
            'is_anonymous' => true,
            'is_public' => true,
            'latitude' => -25.9,
            'longitude' => 32.5,
        ]);
        DB::table('incident_updates')->insert([
            'incident_id' => $incident->id,
            'user_id' => $police->id,
            'status' => 'investigating',
            'observation' => 'OBSERVACAO INTERNA CONFIDENCIAL',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->insertAttachment($incident->id, 'incidents/segredo.jpg');

        try {
            $this->actingAs($citizen, 'sanctum');
            $resp = $this->getJson("/api/citizen/incidents/{$incident->id}")->assertOk();
            $payload = $resp->json('incident');

            foreach (['reported_by', 'assigned_to', 'police_station_id', 'neighborhood_id'] as $hidden) {
                $this->assertArrayNotHasKey($hidden, $payload, "Campo interno exposto: {$hidden}");
            }

            $this->assertSame($incident->reference_code, $payload['reference_code']);
            $this->assertSame('Descricao teste', $payload['description']);
            $this->assertSame('investigating', $payload['status']);
            $this->assertArrayHasKey('incident_date', $payload);

            $this->assertArrayHasKey('updates', $payload);
            $this->assertArrayNotHasKey('observation', $payload['updates'][0]);
            $this->assertArrayNotHasKey('user_id', $payload['updates'][0]);
            $this->assertArrayNotHasKey('user', $payload['updates'][0]);

            $this->assertArrayHasKey('attachments', $payload);
            $this->assertArrayNotHasKey('file_path', $payload['attachments'][0]);

            $this->assertStringNotContainsString('OBSERVACAO INTERNA CONFIDENCIAL', $resp->getContent());
            $this->assertStringNotContainsString('segredo.jpg', $resp->getContent());
        } finally {
            $this->cleanupIds([$citizen->id, $police->id], [$incident->id]);
        }
    }

    public function test_citizen_cannot_view_incident_reported_by_someone_else(): void
    {
        $station = $this->firstStation();
        $citizen = $this->makeUser('citizen');
        $otherCitizen = $this->makeUser('citizen');
        $incident = $this->makeIncident([
            'reported_by' => $otherCitizen->id,
            'police_station_id' => $station,
            'status' => 'pending',
            'is_public' => true,
        ]);

        try {
            $this->actingAs($citizen, 'sanctum');
            $this->getJson("/api/citizen/incidents/{$incident->id}")->assertStatus(403);
        } finally {
            $this->cleanupIds([$citizen->id, $otherCitizen->id], [$incident->id]);
        }
    }

    public function test_citizen_my_incidents_hides_internal_fields(): void
    {
        $station = $this->firstStation();
        $citizen = $this->makeUser('citizen');
        $police = $this->makeUser('police', ['police_station_id' => $station]);
        $incident = $this->makeIncident([
            'reported_by' => $citizen->id,
            'assigned_to' => $police->id,
            'police_station_id' => $station,
            'status' => 'investigating',
            'is_public' => true,
        ]);

        try {
            $this->actingAs($citizen, 'sanctum');
            $resp = $this->getJson('/api/citizen/my-incidents')->assertOk();
            $rows = collect($resp->json('incidents.data'));
            $row = $rows->firstWhere('id', $incident->id);
            $this->assertNotNull($row);
            foreach (['reported_by', 'assigned_to', 'police_station_id', 'neighborhood_id'] as $hidden) {
                $this->assertArrayNotHasKey($hidden, $row, "Campo interno exposto: {$hidden}");
            }
            $this->assertTrue($row['is_mine']);

            $index = $this->getJson('/api/citizen/incidents')->assertOk();
            $indexRow = collect($index->json('incidents.data'))->firstWhere('id', $incident->id);
            if ($indexRow !== null) {
                $this->assertArrayNotHasKey('reported_by', $indexRow);
                $this->assertArrayNotHasKey('assigned_to', $indexRow);
            }
        } finally {
            $this->cleanupIds([$citizen->id, $police->id], [$incident->id]);
        }
    }

    public function test_public_incident_detail_hides_observation_agent_and_file_path(): void
    {
        $station = $this->firstStation();
        $viewer = $this->makeUser('citizen');
        $police = $this->makeUser('police', ['police_station_id' => $station]);
        $incident = $this->makeIncident([
            'assigned_to' => $police->id,
            'police_station_id' => $station,
            'status' => 'investigating',
            'is_public' => true,
            'latitude' => -25.9,
            'longitude' => 32.5,
        ]);
        DB::table('incident_updates')->insert([
            'incident_id' => $incident->id,
            'user_id' => $police->id,
            'status' => 'investigating',
            'observation' => 'NOTA OPERACIONAL RESTRITA',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->insertAttachment($incident->id, 'incidents/restrito.jpg');

        try {
            $this->actingAs($viewer, 'sanctum');
            $resp = $this->getJson("/api/incidents/{$incident->id}")->assertOk();
            $payload = $resp->json();

            $this->assertSame($incident->reference_code, $payload['reference_code']);
            $this->assertArrayNotHasKey('reported_by', $payload);
            $this->assertArrayNotHasKey('assigned_to', $payload);
            $this->assertArrayNotHasKey('observation', $payload['updates'][0]);
            $this->assertArrayNotHasKey('user', $payload['updates'][0]);
            $this->assertArrayNotHasKey('file_path', $payload['attachments'][0]);
            $this->assertStringNotContainsString('NOTA OPERACIONAL RESTRITA', $resp->getContent());
        } finally {
            $this->cleanupIds([$viewer->id, $police->id], [$incident->id]);
        }
    }

    // ---------------------------------------------------------------------
    // 4/5. Anexos: acesso autenticado, compatibilidade Super Admin, storage
    // ---------------------------------------------------------------------

    public function test_attachment_download_resolves_private_and_legacy_public_disks(): void
    {
        Storage::fake('incident_attachments');
        Storage::fake('public');

        $stationA = $this->firstStation();
        $stationB = (int) DB::table('police_stations')->where('id', '!=', $stationA)->value('id');
        $owner = $this->makeUser('manager', ['police_station_id' => $stationA]);
        $outsider = $this->makeUser('manager', ['police_station_id' => $stationB ?: $stationA]);

        $incident = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'pending']);
        $privateId = $this->insertAttachment($incident->id, 'incidents/new-private.jpg');
        Storage::disk('incident_attachments')->put('incidents/new-private.jpg', 'private-data');

        $legacyId = $this->insertAttachment($incident->id, 'incidents/old-public.jpg', 'old.jpg');
        Storage::disk('public')->put('incidents/old-public.jpg', 'legacy-data');

        $missingId = $this->insertAttachment($incident->id, 'incidents/missing.jpg', 'missing.jpg');

        try {
            $this->actingAs($owner, 'sanctum');
            $this->get("/api/incidents/{$incident->id}/attachments/{$privateId}")->assertOk();
            $this->get("/api/incidents/{$incident->id}/attachments/{$legacyId}")->assertOk();
            $this->getJson("/api/incidents/{$incident->id}/attachments/{$missingId}")->assertStatus(404);

            $this->actingAs($outsider, 'sanctum');
            $this->getJson("/api/incidents/{$incident->id}/attachments/{$privateId}")->assertStatus(403);
        } finally {
            $this->cleanupIds([$owner->id, $outsider->id], [$incident->id]);
        }
    }

    public function test_super_admin_attachment_contract_requires_auth_and_belongs_to_incident(): void
    {
        $this->getJson('/api/super-admin/incidents/1/attachments/1')->assertStatus(401);
    }

    public function test_super_admin_can_download_attachment_and_it_is_audited(): void
    {
        Storage::fake('incident_attachments');
        Storage::fake('public');

        $station = $this->firstStation();
        $superAdmin = SuperAdminUser::create([
            'name' => 'Super Admin Test',
            'email' => uniqid('superadmin_', true) . '@example.test',
            'password' => 'password123',
            'status' => 'active',
        ]);
        $incident = $this->makeIncident(['police_station_id' => $station, 'status' => 'pending']);
        $attachmentId = $this->insertAttachment($incident->id, 'incidents/sa-private.jpg');
        Storage::disk('incident_attachments')->put('incidents/sa-private.jpg', 'sa-data');

        $otherIncident = $this->makeIncident(['police_station_id' => $station, 'status' => 'pending']);
        $foreignAttachmentId = $this->insertAttachment($otherIncident->id, 'incidents/foreign.jpg');

        try {
            $this->actingAs($superAdmin, 'super_admin');
            $this->get("/api/super-admin/incidents/{$incident->id}/attachments/{$attachmentId}")->assertOk();

            $this->assertDatabaseHas('super_admin_audit_logs', [
                'super_admin_user_id' => $superAdmin->id,
                'event' => 'incident_attachment_accessed',
                'entity_id' => $incident->id,
            ]);

            // Anexo que não pertence à ocorrência indicada => 404.
            $this->getJson("/api/super-admin/incidents/{$incident->id}/attachments/{$foreignAttachmentId}")
                ->assertStatus(404);
        } finally {
            $this->cleanupIds([], [$incident->id, $otherIncident->id], [$superAdmin->id]);
        }
    }

    // ---------------------------------------------------------------------
    // 6. Atribuição (IncidentAssignmentService) com fixtures controladas
    // ---------------------------------------------------------------------

    public function test_assignment_rules_with_controlled_fixtures(): void
    {
        $station = $this->firstStation();
        $manager = $this->makeUser('manager', ['police_station_id' => $station]);
        $policeOk = $this->makeUser('police', ['police_station_id' => $station]);
        $policeInactive = $this->makeUser('police', ['police_station_id' => $station, 'status' => 'inactive']);
        $notPolice = $this->makeUser('manager', ['police_station_id' => $station]);
        $incident = $this->makeIncident(['police_station_id' => $station, 'status' => 'pending']);

        try {
            $this->actingAs($manager, 'sanctum');

            $this->postJson("/api/manager/incidents/{$incident->id}/assign", ['assigned_to' => $policeInactive->id])
                ->assertStatus(422)->assertJsonValidationErrors(['assigned_to']);
            $this->postJson("/api/manager/incidents/{$incident->id}/assign", ['assigned_to' => $notPolice->id])
                ->assertStatus(422)->assertJsonValidationErrors(['assigned_to']);

            $this->postJson("/api/manager/incidents/{$incident->id}/assign", ['assigned_to' => $policeOk->id])
                ->assertOk();

            $incident->refresh();
            $this->assertSame($policeOk->id, $incident->assigned_to);
            $this->assertSame('investigating', $incident->status);
            $this->assertDatabaseHas('incident_events', ['incident_id' => $incident->id, 'type' => 'assigned']);
        } finally {
            $this->cleanupIds([$manager->id, $policeOk->id, $policeInactive->id, $notPolice->id], [$incident->id]);
        }
    }

    public function test_district_scope_with_controlled_fixtures(): void
    {
        $districtA = (int) DB::table('districts')->insertGetId([
            'name' => 'Distrito Teste A ' . uniqid(),
            'province' => 'Maputo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $districtB = (int) DB::table('districts')->insertGetId([
            'name' => 'Distrito Teste B ' . uniqid(),
            'province' => 'Maputo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $stationA = (int) DB::table('police_stations')->insertGetId([
            'name' => 'Esquadra Fixture A ' . uniqid(),
            'code' => 'FXA-' . uniqid(),
            'district_id' => $districtA,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $stationB = (int) DB::table('police_stations')->insertGetId([
            'name' => 'Esquadra Fixture B ' . uniqid(),
            'code' => 'FXB-' . uniqid(),
            'district_id' => $districtB,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $commanderA = $this->makeUser('district_commander', ['district_id' => $districtA]);
        $policeA = $this->makeUser('police', ['police_station_id' => $stationA]);
        $policeB = $this->makeUser('police', ['police_station_id' => $stationB]);
        $incidentA = $this->makeIncident(['police_station_id' => $stationA, 'status' => 'pending']);
        $incidentB = $this->makeIncident(['police_station_id' => $stationB, 'status' => 'pending']);

        try {
            $this->actingAs($commanderA, 'sanctum');

            // Agente de outra subunidade/distrito => rejeitado.
            $this->postJson("/api/district-commander/incidents/{$incidentB->id}/assign", ['assigned_to' => $policeB->id])
                ->assertStatus(403);

            // Dentro do distrito autorizado => aceite.
            $this->postJson("/api/district-commander/incidents/{$incidentA->id}/assign", ['assigned_to' => $policeA->id])
                ->assertOk();
            $incidentA->refresh();
            $this->assertSame($policeA->id, $incidentA->assigned_to);
        } finally {
            $this->cleanupIds(
                [$commanderA->id, $policeA->id, $policeB->id],
                [$incidentA->id, $incidentB->id],
                [],
                [$stationA, $stationB],
                [$districtA, $districtB]
            );
        }
    }

    // ---------------------------------------------------------------------
    // 9. Encaminhamento SERNIC
    // ---------------------------------------------------------------------

    public function test_sernic_forward_flow_and_access_restriction(): void
    {
        $station = $this->firstStation();
        $manager = $this->makeUser('manager', ['police_station_id' => $station]);
        $sernic = $this->makeUser('sernic_officer');
        $otherSernic = $this->makeUser('sernic_officer');
        $police = $this->makeUser('police', ['police_station_id' => $station]);
        $incident = $this->makeIncident(['police_station_id' => $station, 'status' => 'pending']);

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
            $this->assertDatabaseHas('incident_events', [
                'incident_id' => $incident->id,
                'type' => 'forwarded_to_sernic',
            ]);

            $this->actingAs($sernic, 'sanctum');
            $this->getJson("/api/sernic/incidents/{$incident->id}")->assertOk();
            $list = $this->getJson('/api/sernic/incidents')->assertOk();
            $ids = collect($list->json('incidents.data'))->pluck('id')->all();
            $this->assertContains($incident->id, $ids);

            $this->actingAs($otherSernic, 'sanctum');
            $this->getJson("/api/sernic/incidents/{$incident->id}")->assertStatus(403);
            $otherList = $this->getJson('/api/sernic/incidents')->assertOk();
            $otherIds = collect($otherList->json('incidents.data'))->pluck('id')->all();
            $this->assertNotContains($incident->id, $otherIds);
        } finally {
            $this->cleanupIds([$manager->id, $sernic->id, $otherSernic->id, $police->id], [$incident->id]);
        }
    }

    // ---------------------------------------------------------------------
    // 8/10/11. Fluxo integrado de atendimento
    // ---------------------------------------------------------------------

    public function test_integrated_incident_flow_from_reception_to_citizen_followup(): void
    {
        $station = $this->firstStation();
        $point = $this->pointInsideStudyArea();
        $citizen = $this->makeUser('citizen');
        $manager = $this->makeUser('manager', ['police_station_id' => $station]);
        $police = $this->makeUser('police', ['police_station_id' => $station]);
        $incident = $this->makeIncident([
            'reported_by' => $citizen->id,
            'police_station_id' => $station,
            'status' => 'pending',
            'is_public' => true,
            'latitude' => $point['lat'] ?? -25.9,
            'longitude' => $point['lng'] ?? 32.5,
        ]);

        try {
            // Etapa 2 — Recepção: a subunidade responsável consulta a ocorrência.
            $this->actingAs($manager, 'sanctum');
            $list = $this->getJson('/api/manager/incidents')->assertOk();
            $this->assertContains($incident->id, collect($list->json('incidents.data'))->pluck('id')->all());
            $this->getJson("/api/manager/incidents/{$incident->id}")->assertOk()
                ->assertJsonPath('incident.reference_code', $incident->reference_code);

            // Etapa 3 — Atribuição autorizada a agente elegível.
            $this->postJson("/api/manager/incidents/{$incident->id}/assign", [
                'assigned_to' => $police->id,
                'observation' => 'Atribuída para atendimento',
            ])->assertOk();
            $incident->refresh();
            $this->assertSame($police->id, $incident->assigned_to);
            $this->assertSame('investigating', $incident->status);

            // Etapa 4 — Atendimento pelo agente atribuído.
            $this->actingAs($police, 'sanctum');
            $this->getJson("/api/police/incidents/{$incident->id}")->assertOk()
                ->assertJsonPath('incident.assigned_to', $police->id);

            $geo = app(MapService::class)->getIncidentsGeoJson(
                $station,
                [],
                null,
                $point !== null,
                null,
                null,
                null,
                ['public_only' => false, 'include_private' => true, 'viewer_user_id' => $police->id]
            );
            $feature = collect($geo['features'])->firstWhere('properties.id', $incident->id);
            $this->assertNotNull($feature);
            $this->assertTrue($feature['properties']['is_assigned_to_me']);

            // Actualização de estado autorizada.
            $this->putJson("/api/police/incidents/{$incident->id}/update", [
                'status' => 'investigating',
                'observation' => 'Em atendimento no local',
            ])->assertOk();

            // Etapa 5 — Conclusão.
            $this->putJson("/api/police/incidents/{$incident->id}/update", [
                'status' => 'resolved',
                'observation' => 'Ocorrência resolvida',
            ])->assertOk();
            $incident->refresh();
            $this->assertSame('resolved', $incident->status);
            $this->assertNotNull($incident->resolved_at);
            $this->assertDatabaseHas('incident_events', ['incident_id' => $incident->id, 'type' => 'resolved']);

            // Protecção contra reabertura indevida.
            $this->putJson("/api/police/incidents/{$incident->id}/update", [
                'status' => 'pending',
                'observation' => 'Tentar reabrir',
            ])->assertStatus(422);

            // Etapa 6 — Acompanhamento pelo cidadão, sem dados internos.
            $this->actingAs($citizen, 'sanctum');
            $citizenResp = $this->getJson("/api/citizen/incidents/{$incident->id}")->assertOk();
            $citizenPayload = $citizenResp->json('incident');
            $this->assertSame('resolved', $citizenPayload['status']);
            $this->assertArrayNotHasKey('assigned_to', $citizenPayload);
            $this->assertArrayNotHasKey('reported_by', $citizenPayload);
            $this->assertStringNotContainsString('Ocorrência resolvida', $citizenResp->getContent());
            $this->assertStringNotContainsString('Em atendimento no local', $citizenResp->getContent());
        } finally {
            $this->cleanupIds([$citizen->id, $manager->id, $police->id], [$incident->id]);
        }
    }

    // ---------------------------------------------------------------------
    // 10. Contratos cartográficos
    // ---------------------------------------------------------------------

    public function test_cartographic_contracts_protect_private_incidents_and_scope(): void
    {
        $station = $this->firstStation();
        $admin = $this->makeUser('admin');
        $private = $this->makeIncident([
            'police_station_id' => $station,
            'status' => 'pending',
            'latitude' => -25.91,
            'longitude' => 32.51,
            'is_public' => false,
            'area_estudo_id' => 1,
        ]);

        try {
            $this->getJson('/api/admin/incidents-map')->assertStatus(401);

            $this->actingAs($admin, 'sanctum');
            $adminResp = $this->getJson('/api/admin/incidents-map?area_de_estudo=0')->assertOk();
            $adminIds = collect($adminResp->json('features'))->pluck('properties.id')->map(fn ($v) => (int) $v)->all();
            $this->assertContains($private->id, $adminIds);

            $publicResp = $this->getJson('/api/map/incidents?area_de_estudo=1')->assertOk();
            $publicIds = collect($publicResp->json('features'))->pluck('properties.id')->map(fn ($v) => (int) $v)->all();
            $this->assertNotContains($private->id, $publicIds);

            $this->getJson('/api/super-admin/map/incidents')->assertStatus(401);
        } finally {
            $this->cleanupIds([$admin->id], [$private->id]);
        }
    }

    public function test_super_admin_map_contract_requires_super_admin_guard(): void
    {
        $this->getJson('/api/super-admin/map/incidents')->assertStatus(401);
    }

    // ---------------------------------------------------------------------
    // 12. Preservação dos registos históricos (leitura)
    // ---------------------------------------------------------------------

    public function test_historical_anonymous_cases_remain_untouched(): void
    {
        $anon = DB::table('incidents')->where('reference_code', 'ANON-6B0EFD58589F5')->first();
        $mc = DB::table('incidents')->where('reference_code', 'MC-2026-0061')->first();

        $this->assertNotNull($anon);
        $this->assertNotNull($mc);
        $this->assertTrue((bool) $anon->is_public);
        $this->assertTrue((bool) $anon->is_anonymous);
        $this->assertTrue((bool) $mc->is_anonymous);
        $this->assertNotNull($mc->reported_by);
    }
}
