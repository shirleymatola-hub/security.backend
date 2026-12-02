<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Services\IncidentCategoryClassifierService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class IncidentCategoryClassifierTest extends TestCase
{
    private IncidentCategoryClassifierService $classifier;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite :memory: apenas.');
        }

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

        foreach ([
            ['name' => 'Roubo', 'slug' => 'roubo'],
            ['name' => 'Furto', 'slug' => 'furto'],
            ['name' => 'Violência Doméstica', 'slug' => 'violencia-domestica'],
            ['name' => 'Acidente de Viação', 'slug' => 'acidente-de-viacao'],
            ['name' => 'Incêndio', 'slug' => 'incendio'],
            ['name' => 'Vandalismo', 'slug' => 'vandalismo'],
            ['name' => 'Perturbação da Ordem Pública', 'slug' => 'perturbacao-ordem-publica'],
            ['name' => 'Pessoa Desaparecida', 'slug' => 'pessoa-desaparecida'],
            ['name' => 'Desastre Natural', 'slug' => 'desastre-natural'],
            ['name' => 'Fraude', 'slug' => 'fraude'],
            ['name' => 'Agressão Física', 'slug' => 'agressao-fisica'],
            ['name' => 'Homicídio', 'slug' => 'homicidio'],
            ['name' => 'Tráfico de Drogas', 'slug' => 'trafico-de-drogas'],
            ['name' => 'Violação', 'slug' => 'violacao'],
            ['name' => 'Outro', 'slug' => 'outro'],
        ] as $category) {
            Category::create($category);
        }

        $this->classifier = new IncidentCategoryClassifierService();
    }

    public function test_roubo_de_telefone_is_classified_as_roubo(): void
    {
        $result = $this->classifier->classify('Roubo de telefone, roubado por um jovem magro alto e escuro.');

        $this->assertTrue($result->assignable);
        $this->assertSame('roubo', $result->categorySlug);
        $this->assertFalse($result->ambiguous);
    }

    public function test_roubo_de_carro_is_classified_as_roubo(): void
    {
        $result = $this->classifier->classify('Roubo de carro, toyota mazda preto, um jovem roubo esta tarde.');

        $this->assertTrue($result->assignable);
        $this->assertSame('roubo', $result->categorySlug);
    }

    public function test_furto_de_telefone_is_classified_as_furto(): void
    {
        $result = $this->classifier->classify('Furto de telefone no mercado.');

        $this->assertTrue($result->assignable);
        $this->assertSame('furto', $result->categorySlug);
    }

    public function test_classification_is_case_and_accent_insensitive(): void
    {
        $upper = $this->classifier->classify('ROUBO DE TELEFONE');
        $mixed = $this->classifier->classify('roubo de telefone');
        $accent = $this->classifier->classify('Incêndio numa casa');

        $this->assertSame('roubo', $upper->categorySlug);
        $this->assertSame('roubo', $mixed->categorySlug);
        $this->assertSame('incendio', $accent->categorySlug);
    }

    public function test_ambiguous_description_is_not_assignable(): void
    {
        $result = $this->classifier->classify('Roubo ou furto de telefone, não sei se houve violência.');

        $this->assertFalse($result->assignable);
        $this->assertTrue($result->ambiguous);
        $this->assertNull($result->categoryId);
    }

    public function test_insufficient_or_generic_description_is_not_assignable(): void
    {
        $result = $this->classifier->classify('Preciso de ajuda, aconteceu algo.');

        $this->assertFalse($result->assignable);
        $this->assertNull($result->categoryId);
        $this->assertContains($result->reason, ['no_match', 'low_confidence', 'insufficient_description']);
    }

    public function test_audio_only_placeholder_is_not_assignable(): void
    {
        $result = $this->classifier->classify('[Audio: incidents/audio/test.webm]');

        $this->assertFalse($result->assignable);
        $this->assertNull($result->categoryId);
    }

    public function test_negation_prevents_false_positive(): void
    {
        $result = $this->classifier->classify('Não foi roubo, foi apenas uma conversa.');

        $this->assertFalse($result->assignable);
        $this->assertNotSame('roubo', $result->categorySlug);
    }

    public function test_inactive_category_is_not_assigned(): void
    {
        Category::where('slug', 'roubo')->update(['is_active' => false]);

        $result = $this->classifier->classify('Roubo de telefone');

        $this->assertNotSame('roubo', $result->categorySlug);
    }

    public function test_outro_is_never_auto_assigned(): void
    {
        $result = $this->classifier->classify('Outro problema estranho.');

        $this->assertNotSame('outro', $result->categorySlug);
    }

    public function test_roubo_de_telefone_case(): void
    {
        $result = $this->classifier->classify('Roubo de telefone, roubado por um jovem magro alto e escuro.');
        $this->assertSame('roubo', $result->categorySlug);
        $this->assertTrue($result->assignable);
    }

    public function test_roubo_de_carro_case(): void
    {
        $result = $this->classifier->classify('Roubaram o meu carro ontem à noite.');
        $this->assertSame('roubo', $result->categorySlug);
    }

    public function test_furto_de_telefone_case(): void
    {
        $result = $this->classifier->classify('Furtaram o meu telefone na paragem, ninguém me ameaçou.');
        $this->assertSame('furto', $result->categorySlug);
    }

    public function test_ambiguous_roubo_ou_furto_case(): void
    {
        $result = $this->classifier->classify('Roubo ou furto de telefone, não sei se houve violência.');
        $this->assertFalse($result->assignable);
        $this->assertTrue($result->ambiguous);
    }
}