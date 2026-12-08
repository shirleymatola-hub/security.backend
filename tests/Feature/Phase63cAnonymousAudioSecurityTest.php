<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase63cAnonymousAudioSecurityTest extends TestCase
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

        Storage::fake('public');
        Storage::fake('incident_attachments');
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

    private function makeUser(string $role): User
    {
        Role::findOrCreate($role, 'sanctum');
        app('cache')->forget(config('permission.cache.key'));

        $user = User::create([
            'name' => ucfirst($role) . ' Audio Test',
            'email' => uniqid($role . '_audio_', true) . '@example.test',
            'password' => Hash::make('password123'),
            'status' => 'active',
        ]);
        $user->assignRole(Role::findByName($role, 'sanctum'));
        app('cache')->forget(config('permission.cache.key'));

        return $user;
    }

    public function test_anonymous_audio_is_private_and_only_operational_users_can_read_it(): void
    {
        $point = $this->pointInsideStudyArea();

        if ($point === null) {
            $this->markTestSkipped('Sem Area de Estudo valida para o teste.');
        }

        DB::beginTransaction();

        try {
            $response = $this->post('/api/public/anonymous-reports', [
                'description' => 'Comunicacao anonima com audio.',
                'latitude' => $point['lat'],
                'longitude' => $point['lng'],
                'audio_file' => UploadedFile::fake()->create('voz.wav', 8, 'audio/wav'),
            ], ['Accept' => 'application/json'])->assertCreated();

            $incident = Incident::where('reference_code', $response->json('reference_code'))->firstOrFail();
            $attachment = $incident->attachments()->firstOrFail();

            $this->assertSame('audio', $attachment->file_type);
            $this->assertSame('audio/wav', $attachment->mime_type);
            $this->assertTrue(Storage::disk('incident_attachments')->exists($attachment->file_path));
            $this->assertFalse(Storage::disk('public')->exists($attachment->file_path));
            $this->assertStringNotContainsString($attachment->file_path, (string) $incident->description);

            $this->getJson("/api/incidents/{$incident->id}/attachments/{$attachment->id}")
                ->assertStatus(401);

            $citizen = $this->makeUser('citizen');
            $this->actingAs($citizen, 'sanctum');
            $this->getJson("/api/incidents/{$incident->id}/attachments/{$attachment->id}")
                ->assertStatus(403);

            $admin = $this->makeUser('admin');
            $this->actingAs($admin, 'sanctum');
            $download = $this->get("/api/incidents/{$incident->id}/attachments/{$attachment->id}")
                ->assertOk();

            $this->assertStringContainsString('audio/wav', (string) $download->headers->get('content-type'));
            $this->assertStringContainsString('inline', (string) $download->headers->get('content-disposition'));
        } finally {
            DB::rollBack();
        }
    }

    public function test_authenticated_audio_is_private_and_owner_can_play_it(): void
    {
        $point = $this->pointInsideStudyArea();

        if ($point === null) {
            $this->markTestSkipped('Sem Area de Estudo valida para o teste.');
        }

        DB::beginTransaction();

        try {
            $citizen = $this->makeUser('citizen');
            $description = 'Comunicacao autenticada com audio.';

            $response = $this->actingAs($citizen, 'sanctum')->post('/api/citizen/incidents', [
                'description' => $description,
                'latitude' => $point['lat'],
                'longitude' => $point['lng'],
                'audio_file' => UploadedFile::fake()->create('voz.wav', 8, 'audio/wav'),
            ], ['Accept' => 'application/json'])->assertCreated();

            $incident = Incident::where('reported_by', $citizen->id)->firstOrFail();
            $attachment = $incident->attachments()->firstOrFail();

            $this->assertSame($response->json('incident.reference_code'), $incident->reference_code);
            $this->assertSame($description, $incident->description);
            $this->assertStringNotContainsString('[Audio:', (string) $incident->description);
            $this->assertStringNotContainsString($attachment->file_path, (string) $incident->description);
            $this->assertSame('audio', $attachment->file_type);
            $this->assertSame('audio/wav', $attachment->mime_type);
            $this->assertTrue(Storage::disk('incident_attachments')->exists($attachment->file_path));
            $this->assertFalse(Storage::disk('public')->exists($attachment->file_path));

            $playback = $this->get("/api/incidents/{$incident->id}/attachments/{$attachment->id}")
                ->assertOk();

            $this->assertStringContainsString('audio/wav', (string) $playback->headers->get('content-type'));
            $this->assertStringContainsString('inline', (string) $playback->headers->get('content-disposition'));
        } finally {
            DB::rollBack();
        }
    }
}

