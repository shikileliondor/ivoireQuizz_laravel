<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CategoryQuestionProgressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_category_game_progresses_from_easy_to_medium_to_hard(): void
    {
        $history = Category::query()->create(['name' => 'Histoire', 'slug' => 'histoire']);
        $sport = Category::query()->create(['name' => 'Sport', 'slug' => 'sport']);

        $this->questions($history, 'easy', 5);
        $this->questions($history, 'medium', 6);
        $this->questions($history, 'hard', 5);
        $this->questions($history, 'expert', 2);
        $this->questions($sport, 'easy', 10);
        Sanctum::actingAs(User::factory()->create());

        $questions = $this->getJson('/api/quiz/questions?mode=category&category_id='.$history->id)
            ->assertOk()
            ->assertJsonCount(10, 'data.questions')
            ->json('data.questions');

        $this->assertSame([
            'easy', 'easy', 'easy',
            'medium', 'medium', 'medium', 'medium',
            'hard', 'hard', 'hard',
        ], collect($questions)->pluck('difficulty')->all());
        $this->assertSame([$history->id], collect($questions)->pluck('category_id')->unique()->values()->all());
    }

    public function test_missing_difficulties_are_filled_by_neighbouring_levels_in_the_same_category(): void
    {
        $history = Category::query()->create(['name' => 'Histoire', 'slug' => 'histoire']);

        $this->questions($history, 'easy', 1);
        $this->questions($history, 'medium', 6);
        $this->questions($history, 'hard', 1);
        $this->questions($history, 'expert', 4);
        Sanctum::actingAs(User::factory()->create());

        $difficulties = collect($this->getJson('/api/quiz/questions?mode=category&category_id='.$history->id)
            ->assertOk()
            ->assertJsonCount(10, 'data.questions')
            ->json('data.questions'))->pluck('difficulty');

        $this->assertSame([
            'easy',
            'medium', 'medium', 'medium', 'medium', 'medium', 'medium',
            'hard',
            'expert', 'expert',
        ], $difficulties->all());
    }

    private function questions(Category $category, string $difficulty, int $count): void
    {
        foreach (range(1, $count) as $number) {
            $question = Question::query()->create([
                'category_id' => $category->id,
                'question_text' => "{$category->slug} {$difficulty} {$number}",
                'difficulty' => $difficulty,
                'is_active' => true,
            ]);
            $question->answers()->create(['answer_text' => 'Bonne réponse', 'is_correct' => true, 'order' => 1]);
            $question->answers()->create(['answer_text' => 'Mauvaise réponse', 'is_correct' => false, 'order' => 2]);
        }
    }
}
