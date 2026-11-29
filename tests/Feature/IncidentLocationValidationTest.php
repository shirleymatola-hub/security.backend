<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class IncidentLocationValidationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_authenticated_incident_store_rejects_missing_and_invalid_coordinates(): void
    {
        if (! Schema::hasTable('users')) {
            $this->markTestSkipped('Não existe schema de utilizadores para validar o fluxo autenticado.');
        }

        $user = User::whereHas('roles', static function ($query): void {
            $query->where('name', 'citizen');
        })->first();

        if ($user === null) {
            $this->markTestSkipped('Não existe utilizador com a função citizen para validar o fluxo autenticado.');
        }

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/citizen/incidents', [
            'description' => 'Validação de coordenadas sem escrita na base de dados.',
            'latitude' => '',
            'longitude' => 200,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['latitude', 'longitude'])
            ->assertJsonFragment(['A latitude é obrigatória.'])
            ->assertJsonFragment(['A longitude deve estar entre -180 e 180.']);
    }

    public function test_anonymous_report_store_rejects_missing_and_invalid_coordinates(): void
    {
        $response = $this->postJson('/api/public/anonymous-reports', [
            'description' => 'Validação de coordenadas sem escrita na base de dados.',
            'latitude' => 'norte',
            'longitude' => null,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['latitude', 'longitude'])
            ->assertJsonFragment(['A latitude deve ser um número válido.'])
            ->assertJsonFragment(['A longitude é obrigatória.']);
    }

    public function test_authenticated_incident_store_persists_validated_category(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('categories') || ! Schema::hasTable('Area de Estudo')) {
            $this->markTestSkipped('Requer PostgreSQL/PostGIS com as tabelas de categorias e áreas.');
        }

        $user = User::whereHas('roles', static function ($query): void {
            $query->where('name', 'citizen');
        })->first();

        $category = Category::where('is_active', true)->first();

        if ($user === null || $category === null) {
            $this->markTestSkipped('Não existem utilizador citizen ou categoria activa para o teste.');
        }

        $point = $this->matolaAPoint();

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/citizen/incidents', [
            'description' => 'Validação da categoria seleccionada.',
            'category_id' => $category->id,
            'latitude' => $point['latitude'],
            'longitude' => $point['longitude'],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('incident.category_id', $category->id)
            ->assertJsonPath('incident.area_estudo_id', 1);

        $this->assertDatabaseHas('incidents', [
            'id' => $response->json('incident.id'),
            'category_id' => $category->id,
            'area_estudo_id' => 1,
        ]);
    }

    public function test_unresolved_territory_does_not_assign_nearest_station(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('incidents')) {
            $this->markTestSkipped('Requer PostgreSQL/PostGIS com a tabela de ocorrências.');
        }

        $category = Category::first();

        if ($category === null) {
            $this->markTestSkipped('Não existe categoria para o teste.');
        }

        $incident = Incident::create([
            'reference_code' => Incident::generateReferenceCode(),
            'title' => 'Validação de ausência de esquadra',
            'description' => 'Ponto fora da área de estudo não deve ser atribuído à esquadra mais próxima.',
            'category_id' => $category->id,
            'priority' => 'medium',
            'latitude' => 0,
            'longitude' => 0,
            'police_station_id' => null,
            'incident_date' => now(),
            'is_public' => true,
        ]);

        $incident->refresh();

        $this->assertNull($incident->police_station_id);
        $this->assertNull($incident->area_estudo_id);
        $this->assertDatabaseHas('incidents', [
            'id' => $incident->id,
            'police_station_id' => null,
            'area_estudo_id' => null,
        ]);
    }

    public function test_anonymous_report_store_continues_to_work(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('Area de Estudo')) {
            $this->markTestSkipped('Requer PostgreSQL/PostGIS com a área de estudo.');
        }

        $point = $this->matolaAPoint();

        $response = $this->postJson('/api/public/anonymous-reports', [
            'description' => 'Validação do fluxo anónimo após remoção do trigger.',
            'latitude' => $point['latitude'],
            'longitude' => $point['longitude'],
        ]);

        $response->assertStatus(201);
        $this->assertStringStartsWith('ANON-', (string) $response->json('reference_code'));
        $this->assertDatabaseHas('incidents', [
            'reference_code' => $response->json('reference_code'),
            'area_estudo_id' => 1,
        ]);
    }

    public function test_area_form_uses_only_canonical_neighborhoods(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('Area de Estudo') || ! Schema::hasTable('neighborhoods')) {
            $this->markTestSkipped('Requer PostgreSQL/PostGIS com a área de estudo.');
        }

        $response = $this->getJson('/api/public/neighborhoods');

        $response->assertStatus(200)
            ->assertJsonCount(13, 'neighborhoods');

        $areas = collect($response->json('neighborhoods'));

        $this->assertCount(13, $areas->pluck('area_estudo_id')->unique());
        $this->assertFalse($areas->pluck('area_estudo_id')->contains(14));
        $this->assertSame(
            'Matola A',
            $areas->firstWhere('area_estudo_id', 1)['name'] ?? null
        );
    }

    private function matolaAPoint(): array
    {
        $row = DB::selectOne('
            SELECT ST_Y(ST_PointOnSurface(ST_Transform(geom, 4326))) AS latitude,
                   ST_X(ST_PointOnSurface(ST_Transform(geom, 4326))) AS longitude
            FROM "Area de Estudo"
            WHERE id = 1 AND geom IS NOT NULL AND ST_IsValid(geom)
        ');

        if ($row === null || $row->latitude === null || $row->longitude === null) {
            $this->markTestSkipped('Não foi possível obter um ponto interno da Matola A.');
        }

        return [
            'latitude' => (float) $row->latitude,
            'longitude' => (float) $row->longitude,
        ];
    }
}
