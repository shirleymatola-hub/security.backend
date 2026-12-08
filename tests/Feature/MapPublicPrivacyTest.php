<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MapPublicPrivacyTest extends TestCase
{
    private Category $category;
    private array $createdIncidentIds = [];
    private array $createdUserIds = [];
    private ?int $createdCategoryId = null;
    private bool $usingTempSchema = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->usingTempSchema = true;
            Schema::dropIfExists('incidents');
            Schema::dropIfExists('categories');

            Schema::create('categories', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('slug')->unique();
                $table->text('description')->nullable();
                $table->string('icon')->nullable();
                $table->string('color')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });

            Schema::create('incidents', function (Blueprint $table) {
                $table->id();
                $table->string('reference_code')->unique();
                $table->string('title');
                $table->text('description')->nullable();
                $table->unsignedBigInteger('category_id');
                $table->string('priority')->default('medium');
                $table->string('status')->default('pending');
                $table->decimal('latitude', 10, 8)->nullable();
                $table->decimal('longitude', 11, 8)->nullable();
                $table->string('address_detail')->nullable();
                $table->string('neighborhood')->nullable();
                $table->unsignedBigInteger('reported_by')->nullable();
                $table->unsignedBigInteger('assigned_to')->nullable();
                $table->unsignedBigInteger('police_station_id')->nullable();
                $table->dateTime('incident_date')->nullable();
                $table->dateTime('resolved_at')->nullable();
                $table->boolean('is_anonymous')->default(false);
                $table->boolean('is_public')->default(true);
                $table->timestamps();
                $table->softDeletes();
            });

            $this->category = Category::create([
                'name' => 'Teste',
                'slug' => 'teste',
                'color' => '#115cb9',
            ]);

            return;
        }

        if (DB::getDriverName() !== 'pgsql' || DB::getDatabaseName() !== 'smp_55a_descartavel_rw' || getenv('SMP_TEST_DISPOSABLE_DB') !== '1') {
            $this->markTestSkipped('Requer SQLite :memory: ou PostgreSQL/PostGIS na base descartavel smp_55a_descartavel_rw.');
        }
        if (!Schema::hasTable('smp_55a_disposable_marker') || (int) DB::table('smp_55a_disposable_marker')->count() !== 1) {
            $this->markTestSkipped('Marcador da base descartavel ausente.');
        }

        $this->category = Category::first() ?? Category::create([
            'name' => 'Teste Privacidade',
            'slug' => 'teste-privacidade-' . uniqid(),
            'color' => '#115cb9',
            'is_active' => true,
        ]);
        $this->createdCategoryId = $this->category->wasRecentlyCreated ? $this->category->id : null;
    }

    protected function tearDown(): void
    {
        if (!$this->usingTempSchema && $this->createdIncidentIds !== []) {
            DB::table('incident_events')->whereIn('incident_id', $this->createdIncidentIds)->delete();
            DB::table('incident_updates')->whereIn('incident_id', $this->createdIncidentIds)->delete();
            DB::table('incident_attachments')->whereIn('incident_id', $this->createdIncidentIds)->delete();
            DB::table('incidents')->whereIn('id', $this->createdIncidentIds)->delete();
        }
        if (!$this->usingTempSchema && $this->createdUserIds !== []) {
            DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $this->createdUserIds)->delete();
            DB::table('users')->whereIn('id', $this->createdUserIds)->delete();
        }
        if (!$this->usingTempSchema && $this->createdCategoryId !== null) {
            DB::table('categories')->where('id', $this->createdCategoryId)->delete();
        }

        parent::tearDown();
    }

    public function test_heatmap_publico_nao_devolve_ocorrencias_privadas(): void
    {
        if ($this->usingTempSchema) {
            $this->markTestSkipped('Heatmap público aplica filtro espacial PostGIS; validação de privacidade executada na base descartável pgsql.');
        }

        $point = $this->pointInsideStudyArea();
        $public = $this->incident(true, 'PUBLIC-001-' . uniqid(), $point['lat'], $point['lng']);
        $private = $this->incident(false, 'PRIVATE-001-' . uniqid(), $point['lat'] + 0.0001, $point['lng'] + 0.0001);

        $response = $this->getJson('/api/map/heatmap?is_public=0&private=1');

        $response->assertOk();
        $points = collect($response->json());
        $this->assertTrue($points->contains(fn ($p) => abs(((float) $p['lat']) - (float) $public->latitude) < 0.00001
            && abs(((float) $p['lng']) - (float) $public->longitude) < 0.00001));
        $this->assertFalse($points->contains(fn ($p) => abs(((float) $p['lat']) - (float) $private->latitude) < 0.00001
            && abs(((float) $p['lng']) - (float) $private->longitude) < 0.00001));
    }

    public function test_incidents_publico_nao_devolve_ocorrencias_privadas(): void
    {
        $coords = $this->coords();
        $public = $this->incident(true, 'PUBLIC-002-' . uniqid(), $coords['lat'], $coords['lng']);
        $private = $this->incident(false, 'PRIVATE-002-' . uniqid(), $coords['lat'] + 0.001, $coords['lng'] + 0.001);

        $response = $this->getJson('/api/map/incidents?is_public=0&private=1&area_de_estudo=0');

        $response->assertOk();

        $ids = collect($response->json('features'))->pluck('properties.id')->map(fn ($v) => (int) $v)->all();
        $this->assertContains((int) $public->id, $ids);
        $this->assertNotContains((int) $private->id, $ids);
    }

    public function test_feeds_publicos_ocultam_identificadores_internos(): void
    {
        $coords = $this->coords();
        $reporterId = null;
        $assigneeId = null;
        if (!$this->usingTempSchema) {
            $reporter = User::create([
                'name' => 'Reporter Test',
                'email' => uniqid('reporter_', true) . '@example.test',
                'password' => Hash::make('password123'),
                'status' => 'active',
            ]);
            $assignee = User::create([
                'name' => 'Assignee Test',
                'email' => uniqid('assignee_', true) . '@example.test',
                'password' => Hash::make('password123'),
                'status' => 'active',
            ]);
            $this->createdUserIds[] = $reporter->id;
            $this->createdUserIds[] = $assignee->id;
            $reporterId = $reporter->id;
            $assigneeId = $assignee->id;
        }

        $incident = Incident::create([
            'reference_code' => 'PUBLIC-FIELDS-' . uniqid(),
            'title' => 'PUBLIC-FIELDS',
            'category_id' => $this->category->id,
            'priority' => 'medium',
            'status' => 'pending',
            'latitude' => $coords['lat'],
            'longitude' => $coords['lng'],
            'incident_date' => now(),
            'is_public' => true,
            'reported_by' => $reporterId,
            'assigned_to' => $assigneeId,
            'is_anonymous' => false,
        ]);
        $this->createdIncidentIds[] = $incident->id;

        foreach (['/api/incidents', '/api/public/incidents'] as $uri) {
            $response = $this->getJson($uri);
            $response->assertOk();

            $item = $uri === '/api/public/incidents'
                ? collect($response->json('incidents.data'))->firstWhere('reference_code', $incident->reference_code)
                : collect($response->json())->firstWhere('reference_code', $incident->reference_code);

            $this->assertNotNull($item);
            $this->assertSame($incident->reference_code, $item['reference_code']);
            $this->assertArrayHasKey('title', $item);
            $this->assertArrayHasKey('latitude', $item);
            $this->assertArrayHasKey('longitude', $item);

            foreach (['reported_by', 'assigned_to', 'police_station_id', 'is_anonymous'] as $field) {
                $this->assertArrayNotHasKey($field, $item);
            }
        }
    }

    private function coords(): array
    {
        if (!$this->usingTempSchema) {
            $point = $this->pointInsideStudyArea();
            if ($point !== null) return $point;
        }

        return ['lat' => -25.9692, 'lng' => 32.4539];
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

    private function incident(bool $isPublic, string $reference, float $latitude, float $longitude): Incident
    {
        $incident = Incident::create([
            'reference_code' => $reference,
            'title' => $reference,
            'category_id' => $this->category->id,
            'priority' => 'medium',
            'status' => 'pending',
            'latitude' => $latitude,
            'longitude' => $longitude,
            'incident_date' => now(),
            'is_public' => $isPublic,
        ]);
        $this->createdIncidentIds[] = $incident->id;

        return $incident;
    }
}
