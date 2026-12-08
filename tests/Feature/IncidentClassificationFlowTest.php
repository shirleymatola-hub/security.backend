<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Incident;
use App\Models\User;
use App\Services\AreaDeEstudoService;
use App\Services\IncidentLocationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IncidentClassificationFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite :memory: apenas.');
        }

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_anonymous')->default(false);
            $table->unsignedBigInteger('police_station_id')->nullable();
            $table->unsignedBigInteger('district_id')->nullable();
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('icon')->nullable();
            $table->string('color')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('police_stations', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('incidents', function (Blueprint $table): void {
            $table->id();
            $table->string('reference_code')->unique();
            $table->string('title');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('priority')->default('medium');
            $table->string('status')->default('pending');
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->string('address_detail')->nullable();
            $table->string('neighborhood')->nullable();
            $table->unsignedBigInteger('reported_by')->nullable();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->unsignedBigInteger('police_station_id')->nullable();
            $table->unsignedBigInteger('neighborhood_id')->nullable();
            $table->unsignedBigInteger('area_estudo_id')->nullable();
            $table->dateTime('incident_date')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->boolean('is_anonymous')->default(false);
            $table->boolean('is_public')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('incident_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('incident_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('type');
            $table->text('description')->nullable();
            $table->string('old_value')->nullable();
            $table->string('new_value')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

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

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event');
            $table->string('entity_type')->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('description')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });

        foreach ([
            '2026_06_30_150842_create_permission_tables.php',
            '2026_10_04_123944_create_personal_access_tokens_table.php',
        ] as $migration) {
            (include database_path("migrations/{$migration}"))->up();
        }

        app('cache')->forget(config('permission.cache.key'));
        Role::findOrCreate('citizen', 'web');
        Role::findOrCreate('citizen', 'sanctum');
        Role::findOrCreate('manager', 'web');
        Role::findOrCreate('manager', 'sanctum');
        app('cache')->forget(config('permission.cache.key'));

        foreach ([
            ['name' => 'Roubo', 'slug' => 'roubo', 'is_active' => true],
            ['name' => 'Furto', 'slug' => 'furto', 'is_active' => true],
            ['name' => 'Outro', 'slug' => 'outro', 'is_active' => true],
        ] as $category) {
            Category::create($category);
        }

        $this->bindLocationMocks();
        Notification::fake();
        Storage::fake('public');
        Storage::fake('incident_attachments');
    }

    public function test_public_classify_endpoint_returns_suggestion_without_persisting(): void
    {
        $response = $this->postJson('/api/public/incidents/classify', [
            'description' => 'Roubo de telefone na rua',
        ]);

        $response->assertOk()
            ->assertJsonPath('suggestion.category_slug', 'roubo')
            ->assertJsonPath('suggestion.assignable', true);

        $this->assertDatabaseCount('incidents', 0);
    }

    public function test_citizen_incident_is_auto_classified_when_clear(): void
    {
        $user = $this->createUserWithRole('citizen');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/citizen/incidents', [
            'description' => 'Roubo de telefone, roubado por um jovem magro alto e escuro.',
            'latitude' => -25.9,
            'longitude' => 32.5,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('incident.category.slug', 'roubo')
            ->assertJsonPath('classification.applied_source', 'automatic');

        $incident = Incident::firstOrFail();
        $this->assertNotNull($incident->category_id);
        $this->assertDatabaseHas('incident_events', [
            'incident_id' => $incident->id,
            'type' => 'category_auto_assigned',
        ]);
    }

    public function test_citizen_ambiguous_description_remains_unclassified(): void
    {
        $user = $this->createUserWithRole('citizen');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/citizen/incidents', [
            'description' => 'Roubo ou furto de telefone, não sei se houve violência.',
            'latitude' => -25.9,
            'longitude' => 32.5,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('incident.category_id', null)
            ->assertJsonPath('incident.category_name', 'Por classificar')
            ->assertJsonPath('classification.ambiguous', true);

        $incident = Incident::firstOrFail();
        $this->assertNull($incident->category_id);
        $this->assertDatabaseHas('incident_events', [
            'incident_id' => $incident->id,
            'type' => 'category_suggested',
        ]);
    }

    public function test_anonymous_audio_only_report_remains_unclassified(): void
    {
        $response = $this->postJson('/api/public/anonymous-reports', [
            'latitude' => -25.9,
            'longitude' => 32.5,
            'description' => null,
            'audio_file' => \Illuminate\Http\UploadedFile::fake()->create('audio.ogg', 10, 'audio/ogg'),
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('category', null)
            ->assertJsonPath('category_name', 'Por classificar');

        $incident = Incident::firstOrFail();
        $this->assertNull($incident->category_id);
    }

    public function test_manager_can_classify_and_correct_unclassified_incident(): void
    {
        $manager = $this->createUserWithRole('manager', 5);
        $roubo = Category::where('slug', 'roubo')->firstOrFail();
        $furto = Category::where('slug', 'furto')->firstOrFail();

        $incident = Incident::create([
            'reference_code' => 'MC-2099-0001',
            'title' => 'Ocorrência MC-2099-0001',
            'description' => 'Descrição ambígua',
            'category_id' => null,
            'priority' => 'medium',
            'status' => 'pending',
            'latitude' => -25.9,
            'longitude' => 32.5,
            'police_station_id' => 5,
            'incident_date' => now(),
            'is_public' => true,
        ]);

        $assignResponse = $this->actingAs($manager, 'sanctum')
            ->putJson("/api/manager/incidents/{$incident->id}/category", [
                'category_id' => $roubo->id,
                'observation' => 'Atribuição inicial',
            ]);

        $assignResponse->assertOk()
            ->assertJsonPath('incident.category.slug', 'roubo');

        $correctResponse = $this->actingAs($manager, 'sanctum')
            ->putJson("/api/manager/incidents/{$incident->id}/category", [
                'category_id' => $furto->id,
                'observation' => 'Correcção após análise',
            ]);

        $correctResponse->assertOk()
            ->assertJsonPath('incident.category.slug', 'furto');

        $this->assertDatabaseHas('incident_events', [
            'incident_id' => $incident->id,
            'type' => 'category_assigned',
        ]);
        $this->assertDatabaseHas('incident_events', [
            'incident_id' => $incident->id,
            'type' => 'category_corrected',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'category_corrected',
            'entity_id' => $incident->id,
        ]);
    }

    public function test_manager_cannot_update_category_outside_scope(): void
    {
        $manager = $this->createUserWithRole('manager', 5);
        $roubo = Category::where('slug', 'roubo')->firstOrFail();

        $incident = Incident::create([
            'reference_code' => 'MC-2099-0002',
            'title' => 'Ocorrência MC-2099-0002',
            'description' => 'Descrição',
            'category_id' => null,
            'priority' => 'medium',
            'status' => 'pending',
            'latitude' => -25.9,
            'longitude' => 32.5,
            'police_station_id' => 99,
            'incident_date' => now(),
            'is_public' => true,
        ]);

        $response = $this->actingAs($manager, 'sanctum')
            ->putJson("/api/manager/incidents/{$incident->id}/category", [
                'category_id' => $roubo->id,
            ]);

        $response->assertForbidden();
    }

    public function test_unclassified_filter_returns_only_null_categories(): void
    {
        $user = $this->createUserWithRole('citizen');
        $roubo = Category::where('slug', 'roubo')->firstOrFail();

        Incident::create([
            'reference_code' => 'MC-2099-0003',
            'title' => 'Classificada',
            'description' => 'Roubo',
            'category_id' => $roubo->id,
            'priority' => 'medium',
            'status' => 'pending',
            'latitude' => -25.9,
            'longitude' => 32.5,
            'incident_date' => now(),
            'reported_by' => $user->id,
            'is_public' => true,
        ]);

        $unclassified = Incident::create([
            'reference_code' => 'MC-2099-0004',
            'title' => 'Por classificar',
            'description' => 'Sem categoria',
            'category_id' => null,
            'priority' => 'medium',
            'status' => 'pending',
            'latitude' => -25.9,
            'longitude' => 32.5,
            'incident_date' => now(),
            'reported_by' => $user->id,
            'is_public' => true,
        ]);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/citizen/incidents?unclassified=1');

        $response->assertOk();
        $ids = collect($response->json('incidents.data'))->pluck('id')->all();
        $this->assertSame([$unclassified->id], $ids);
    }

    private function createUserWithRole(string $role, ?int $stationId = null): User
    {
        $user = User::create([
            'name' => ucfirst($role) . ' Teste',
            'email' => uniqid($role . '_', true) . '@example.test',
            'password' => Hash::make('password123'),
            'status' => 'active',
            'police_station_id' => $stationId,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function bindLocationMocks(): void
    {
        $locationMock = \Mockery::mock(IncidentLocationService::class);
        $locationMock->shouldReceive('resolve')->andReturnUsing(function ($latitude, $longitude) {
            return [
                'status' => 'territorial_resolvido_pendente_validacao',
                'coordinates' => ['latitude' => (float) $latitude, 'longitude' => (float) $longitude],
                'bairro' => 'Matola A',
                'area_estudo_id' => 1,
                'area_de_atuacao_id' => 1,
                'area_de_atuacao_ids' => [1],
                'police_station_id' => null,
                'police_station_name' => null,
            ];
        });
        $locationMock->shouldReceive('bairroIdentificado')->andReturnUsing(fn (array $resolution) => $resolution['bairro'] ?? null);
        $locationMock->shouldReceive('ensureNoStationForUnresolved')->andReturnNull();

        $areaMock = \Mockery::mock(AreaDeEstudoService::class);
        $areaMock->shouldReceive('canonicalAreas')->andReturn([]);

        $this->app->instance(IncidentLocationService::class, $locationMock);
        $this->app->instance(AreaDeEstudoService::class, $areaMock);
    }
}
