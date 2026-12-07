<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QuickPlayExcludesCampaignsTest extends TestCase
{
    use RefreshDatabase;

    public function test_quick_play_and_category_counts_ignore_city_campaign_questions(): void
    {
        Storage::fake('public');
        $this->artisan('db:seed', ['--force' => true])->assertExitCode(0);
        Sanctum::actingAs(User::factory()->create());

        $categories = collect($this->getJson('/api/categories?has_questions=1')->assertOk()->json('data'))->keyBy('slug');
        // Banques docs/questions (lot de 20 + lot 2), sans aucune question de ville.
        $this->assertEquals([
            'agriculture' => 50, 'culture' => 60, 'economie' => 65, 'education' => 25, 'energie' => 25,
            'gastronomie' => 20, 'geographie' => 90, 'histoire' => 90, 'infrastructures' => 30, 'monuments' => 20,
            'musique' => 20, 'patrimoine' => 35, 'personnalites' => 50, 'sport' => 20,
        ], $categories->map(fn (array $category): int => (int) $category['questions_count'])->sortKeys()->all());

        $geographie = Category::query()->where('slug', 'geographie')->value('id');
        foreach (range(1, 5) as $ignored) {
            $ids = $this->getJson('/api/quiz/questions?mode=category&category_id='.$geographie)->assertOk()->json('data.questions.*.id');
            $this->assertSame(0, Question::query()->whereIn('id', $ids)->whereNotNull('level_id')->count());
        }
    }
}
