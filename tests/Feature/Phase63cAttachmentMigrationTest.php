<?php

namespace Tests\Feature;

use App\Services\IncidentAttachmentMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase63cAttachmentMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Teste de migração usa schema SQLite isolado (:memory:).');
        }

        Schema::dropIfExists('incident_attachments');
        Schema::create('incident_attachments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('incident_id');
            $table->string('file_path');
            $table->string('file_type')->nullable();
            $table->string('original_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamps();
        });

        Storage::fake('public');
        Storage::fake('incident_attachments');
        Storage::fake('incident_attachments_recovery');
        Storage::fake('local');
    }

    private function insertAttachment(
        int $id,
        string $path,
        string $type = 'photo',
        ?string $mime = 'image/jpeg',
        ?int $size = 5,
        int $incidentId = 10
    ): void {
        DB::table('incident_attachments')->insert([
            'id' => $id,
            'incident_id' => $incidentId,
            'file_path' => $path,
            'file_type' => $type,
            'original_name' => basename($path),
            'mime_type' => $mime,
            'size' => $size,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function service(): IncidentAttachmentMigrationService
    {
        return app(IncidentAttachmentMigrationService::class);
    }

    public function test_simulation_does_not_change_files_or_database(): void
    {
        Storage::disk('public')->put('incidents/foto.jpg', 'alpha');
        $this->insertAttachment(1, 'incidents/foto.jpg');

        $result = $this->service()->simulate();

        $this->assertTrue($result['dry_run']);
        $this->assertSame(1, $result['counts']['planned']);
        $this->assertSame('incidents/foto.jpg', DB::table('incident_attachments')->value('file_path'));
        $this->assertTrue(Storage::disk('public')->exists('incidents/foto.jpg'));
        $this->assertFalse(Storage::disk('incident_attachments')->exists('incidents/migrated/10/1/foto.jpg'));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_execution_copies_file_updates_reference_and_preserves_original(): void
    {
        Storage::disk('public')->put('incidents/foto.jpg', 'alpha');
        $this->insertAttachment(1, 'incidents/foto.jpg');

        $result = $this->service()->execute();
        $destination = 'incidents/migrated/10/1/foto.jpg';

        $this->assertSame('completed', $result['status']);
        $this->assertSame(1, $result['counts']['migrated']);
        $this->assertNotNull($result['run_id']);
        $this->assertTrue(Storage::disk('public')->exists('incidents/foto.jpg'));
        $this->assertTrue(Storage::disk('incident_attachments')->exists($destination));
        $this->assertSame('alpha', Storage::disk('incident_attachments')->get($destination));
        $this->assertSame(
            hash('sha256', 'alpha'),
            hash('sha256', Storage::disk('incident_attachments')->get($destination))
        );
        $this->assertSame($destination, DB::table('incident_attachments')->value('file_path'));
        $this->assertSame('image/jpeg', DB::table('incident_attachments')->value('mime_type'));

        $manifestPath = 'incident-attachment-migrations/' . $result['run_id'] . '.json';
        $this->assertTrue(Storage::disk('local')->exists($manifestPath));

        $manifest = json_decode(Storage::disk('local')->get($manifestPath), true);
        $this->assertSame('migrated', $manifest['entries'][0]['status']);
        $this->assertSame($destination, $manifest['entries'][0]['destination_path']);
        $this->assertSame(hash('sha256', 'alpha'), $manifest['entries'][0]['sha256']);
    }

    public function test_repeated_execution_is_idempotent(): void
    {
        Storage::disk('public')->put('incidents/foto.jpg', 'alpha');
        $this->insertAttachment(1, 'incidents/foto.jpg');

        $first = $this->service()->execute();
        $second = $this->service()->execute();

        $this->assertSame(1, $first['counts']['migrated']);
        $this->assertSame(1, $second['counts']['already_migrated']);
        $this->assertCount(1, Storage::disk('incident_attachments')->allFiles());
        $this->assertSame('incidents/migrated/10/1/foto.jpg', DB::table('incident_attachments')->value('file_path'));
        $this->assertTrue(Storage::disk('public')->exists('incidents/foto.jpg'));
    }

    public function test_collision_uses_alternate_path_without_overwriting_existing_file(): void
    {
        $base = 'incidents/migrated/10/1/foto.jpg';
        Storage::disk('public')->put('incidents/foto.jpg', 'alpha');
        Storage::disk('incident_attachments')->put($base, 'beta');
        $this->insertAttachment(1, 'incidents/foto.jpg');

        $result = $this->service()->execute();
        $path = DB::table('incident_attachments')->value('file_path');

        $this->assertSame(1, $result['counts']['migrated']);
        $this->assertSame('beta', Storage::disk('incident_attachments')->get($base));
        $this->assertNotSame($base, $path);
        $this->assertStringStartsWith('incidents/migrated/10/1/foto-', $path);
        $this->assertSame('alpha', Storage::disk('incident_attachments')->get($path));
    }

    public function test_missing_source_is_reported_without_creating_file(): void
    {
        $this->insertAttachment(1, 'incidents/inexistente.jpg');

        $result = $this->service()->execute();

        $this->assertSame('completed_with_issues', $result['status']);
        $this->assertSame(1, $result['counts']['missing_source']);
        $this->assertSame('incidents/inexistente.jpg', DB::table('incident_attachments')->value('file_path'));
        $this->assertSame([], Storage::disk('incident_attachments')->allFiles());
    }

    public function test_invalid_path_is_rejected(): void
    {
        $this->insertAttachment(1, '../segredo.jpg');

        $result = $this->service()->execute();

        $this->assertSame('completed_with_issues', $result['status']);
        $this->assertSame(1, $result['counts']['invalid_path']);
        $this->assertSame('../segredo.jpg', DB::table('incident_attachments')->value('file_path'));
        $this->assertSame([], Storage::disk('incident_attachments')->allFiles());
    }

    public function test_existing_private_copy_recovers_database_reference(): void
    {
        $destination = 'incidents/migrated/10/1/foto.jpg';
        Storage::disk('public')->put('incidents/foto.jpg', 'alpha');
        Storage::disk('incident_attachments')->put($destination, 'alpha');
        $this->insertAttachment(1, 'incidents/foto.jpg');

        $result = $this->service()->execute();

        $this->assertSame(1, $result['counts']['recovered']);
        $this->assertSame($destination, DB::table('incident_attachments')->value('file_path'));
        $this->assertTrue(Storage::disk('public')->exists('incidents/foto.jpg'));
    }

    public function test_rollback_restores_source_reference_and_keeps_private_copy(): void
    {
        Storage::disk('public')->put('incidents/foto.jpg', 'alpha');
        $this->insertAttachment(1, 'incidents/foto.jpg');

        $result = $this->service()->execute();
        $rollback = $this->service()->rollback($result['run_id'], false);

        $this->assertSame(1, $rollback['counts']['rolled_back']);
        $this->assertSame('incidents/foto.jpg', DB::table('incident_attachments')->value('file_path'));
        $this->assertTrue(Storage::disk('public')->exists('incidents/foto.jpg'));
        $this->assertTrue(Storage::disk('incident_attachments')->exists('incidents/migrated/10/1/foto.jpg'));
    }

    public function test_quarantine_simulation_does_not_move_public_source(): void
    {
        Storage::disk('public')->put('incidents/foto.jpg', 'alpha');
        $this->insertAttachment(1, 'incidents/foto.jpg');

        $result = $this->service()->execute();
        $quarantine = $this->service()->quarantine($result['run_id']);

        $this->assertTrue($quarantine['dry_run']);
        $this->assertSame(1, $quarantine['counts']['quarantine_planned']);
        $this->assertTrue(Storage::disk('public')->exists('incidents/foto.jpg'));
        $this->assertFalse(Storage::disk('incident_attachments_recovery')->exists(
            'quarantine/' . $result['run_id'] . '/incidents/foto.jpg'
        ));
    }

    public function test_quarantine_removes_public_source_and_rollback_restores_from_recovery(): void
    {
        Storage::disk('public')->put('incidents/foto.jpg', 'alpha');
        $this->insertAttachment(1, 'incidents/foto.jpg');

        $execution = $this->service()->execute();
        $runId = $execution['run_id'];
        $destination = 'incidents/migrated/10/1/foto.jpg';
        $recoveryPath = 'quarantine/' . $runId . '/incidents/foto.jpg';

        $quarantine = $this->service()->quarantine($runId, false);

        $this->assertSame(1, $quarantine['counts']['quarantined']);
        $this->assertFalse(Storage::disk('public')->exists('incidents/foto.jpg'));
        $this->assertTrue(Storage::disk('incident_attachments_recovery')->exists($recoveryPath));
        $this->assertSame('alpha', Storage::disk('incident_attachments_recovery')->get($recoveryPath));
        $this->assertTrue(Storage::disk('incident_attachments')->exists($destination));
        $this->assertSame($destination, DB::table('incident_attachments')->value('file_path'));

        $second = $this->service()->quarantine($runId, false);
        $this->assertSame(1, $second['counts']['already_quarantined']);
        $this->assertCount(1, Storage::disk('incident_attachments_recovery')->allFiles());

        $manifest = json_decode(Storage::disk('local')->get('incident-attachment-migrations/' . $runId . '.json'), true);
        $this->assertSame('quarantined', $manifest['entries'][0]['quarantine']['status']);
        $this->assertSame($recoveryPath, $manifest['entries'][0]['quarantine']['recovery_path']);
        $this->assertSame(hash('sha256', 'alpha'), $manifest['entries'][0]['quarantine']['sha256']);

        $rollback = $this->service()->rollback($runId, false);

        $this->assertSame(1, $rollback['counts']['rolled_back_from_recovery']);
        $this->assertTrue(Storage::disk('public')->exists('incidents/foto.jpg'));
        $this->assertSame('alpha', Storage::disk('public')->get('incidents/foto.jpg'));
        $this->assertSame('incidents/foto.jpg', DB::table('incident_attachments')->value('file_path'));
        $this->assertTrue(Storage::disk('incident_attachments')->exists($destination));
        $this->assertTrue(Storage::disk('incident_attachments_recovery')->exists($recoveryPath));
    }

    public function test_public_resources_outside_incidents_are_not_moved(): void
    {
        Storage::disk('public')->put('logos/logo.png', 'logo');

        $result = $this->service()->execute();

        $this->assertSame(0, $result['total']);
        $this->assertTrue(Storage::disk('public')->exists('logos/logo.png'));
        $this->assertFalse(Storage::disk('incident_attachments')->exists('logos/logo.png'));
    }
}
