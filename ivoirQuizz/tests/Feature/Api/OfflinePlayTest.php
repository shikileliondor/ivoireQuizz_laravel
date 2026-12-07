<?php

namespace Tests\Feature\Api;

use App\Models\Answer;
use App\Models\Category;
use App\Models\City;
use App\Models\GameSession;
use App\Models\Level;
use App\Models\Question;
use App\Models\Region;
use App\Models\User;
use App\Models\UserLife;
use App\Models\UserStreak;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Fixtures\GameWorld;
use Tests\TestCase;

/** Jeu hors ligne : paquets à télécharger, puis parties renvoyées au retour du réseau. */
class OfflinePlayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_quick_play_pack_holds_the_text_bank_with_answers_and_today_daily_quiz(): void
    {
        $histoire = Category::query()->create(['name' => 'Histoire', 'slug' => 'histoire']);
        $logos = Category::query()->create(['name' => 'Logos', 'slug' => Category::LOGOS]);
        [$text] = $this->quickQuestion($histoire, 'Texte');
        $this->quickQuestion($histoire, 'Avec image', ['type' => 'image', 'image' => 'questions/x.png']);
        $this->quickQuestion($logos, 'Logo');
        $level = $this->level($this->city('ville', 1), 1);
        Sanctum::actingAs(User::factory()->create());

        $data = $this->getJson('/api/quiz/offline-pack')->assertOk()->json('data');

        $this->assertSame([$text->id], array_column($data['questions'], 'id'));
        $this->assertEqualsCanonicalizing([true, false], array_column($data['questions'][0]['options'], 'is_correct'));
        $this->assertSame(now()->toDateString(), $data['daily']['date']);
        $this->assertNotContains($level->questions()->value('id'), array_column($data['daily']['questions'], 'id'));
        $this->assertSame(0, GameSession::query()->count(), 'Télécharger le paquet ne démarre aucune partie.');
    }

    public function test_a_quick_game_sent_twice_is_recorded_and_paid_once(): void
    {
        $user = User::factory()->create(['coins' => 0]);
        Sanctum::actingAs($user);
        $payload = $this->quickGame(['client_id' => (string) Str::uuid(), 'played_at' => now()->subHour()->toIso8601String()]);

        $first = $this->postJson('/api/sessions', $payload)->assertCreated()->json('data');
        $coins = (int) $user->fresh()->coins;
        $this->assertGreaterThan(0, $coins);

        $this->postJson('/api/sessions', $payload)->assertOk()
            ->assertJsonPath('data.id', $first['id'])
            ->assertJsonPath('data.coins_earned', $first['coins_earned']);
        $this->assertSame(1, GameSession::query()->count());
        $this->assertSame($coins, (int) $user->fresh()->coins);
        $this->assertTrue((bool) GameSession::query()->value('played_offline'));
    }

    public function test_a_quick_game_played_yesterday_counts_for_yesterday(): void
    {
        $user = User::factory()->create(['coins' => 0]);
        UserStreak::query()->create(['user_id' => $user->id, 'current_streak' => 4, 'longest_streak' => 4, 'last_played_date' => now()->subDays(2)->toDateString()]);
        Sanctum::actingAs($user);
        $yesterday = now()->subDay()->setTime(20, 0);

        $this->postJson('/api/sessions', $this->quickGame(['mode' => 'daily', 'client_id' => (string) Str::uuid(), 'played_at' => $yesterday->toIso8601String()]))->assertCreated();

        $streak = UserStreak::query()->where('user_id', $user->id)->first();
        $this->assertSame(5, (int) $streak->current_streak);
        $this->assertTrue($streak->last_played_date->isSameDay($yesterday));
        $this->assertTrue(GameSession::query()->first()->finished_at->equalTo($yesterday));
        $this->assertDatabaseMissing('reward_transactions', ['user_id' => $user->id, 'source_type' => 'daily_quiz']);
    }

    public function test_a_quick_game_older_than_seven_days_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/sessions', $this->quickGame(['client_id' => (string) Str::uuid(), 'played_at' => now()->subDays(8)->toIso8601String()]))
            ->assertStatus(422)->assertJsonValidationErrors('played_at');
    }

    public function test_city_pack_is_refused_for_a_locked_city_and_lists_every_level_of_an_unlocked_one(): void
    {
        [$first] = $this->world();
        Sanctum::actingAs(User::factory()->create());

        $locked = City::query()->where('slug', 'ville-b')->value('id');
        $this->getJson("/api/v1/offline/cities/{$locked}/pack")->assertStatus(422)->assertJsonPath('errors.reason', 'city_locked');

        $pack = $this->getJson("/api/v1/offline/cities/{$first->city_id}/pack")->assertOk()->json('data');
        $this->assertSame([true, false], array_column($pack['levels'], 'is_unlocked'));
        $this->assertCount(3, $pack['levels'][1]['questions']);
        $this->assertContains(true, array_column($pack['levels'][1]['questions'][0]['answers'], 'is_correct'));
        $this->assertSame(5, $pack['lives']['lives']);
    }

    public function test_offline_campaign_games_replay_in_order_unlock_the_next_level_and_are_paid_once(): void
    {
        [$first, $second] = $this->world();
        $user = User::factory()->create(['coins' => 0]);
        Sanctum::actingAs($user);

        // Le niveau 2 était verrouillé au téléchargement : il s'ouvre en rejouant le niveau 1.
        $game1 = $this->campaignGame($first, correct: true);
        $this->postJson('/api/v1/offline/game-sessions', $game1)->assertCreated()->assertJsonPath('data.status', 'completed');
        $this->postJson('/api/v1/offline/game-sessions', $this->campaignGame($second, correct: true))->assertCreated()->assertJsonPath('data.status', 'completed');
        $coins = (int) $user->fresh()->coins;

        $this->postJson('/api/v1/offline/game-sessions', $game1)->assertOk()->assertJsonPath('data.already_synced', true);
        $this->assertSame($coins, (int) $user->fresh()->coins);
        $this->assertSame(2, GameSession::query()->where('played_offline', true)->count());
        $this->assertDatabaseHas('user_level_progress', ['user_id' => $user->id, 'level_id' => $second->id, 'is_completed' => true]);
    }

    public function test_offline_campaign_game_is_refused_on_a_locked_level_or_foreign_questions(): void
    {
        [$first, $second] = $this->world();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/offline/game-sessions', $this->campaignGame($second, correct: true))
            ->assertStatus(422)->assertJsonPath('errors.reason', 'level_locked');

        $foreign = $this->campaignGame($first, correct: true);
        $foreign['answers'][0]['question_id'] = $second->questions()->value('id');
        $this->postJson('/api/v1/offline/game-sessions', $foreign)
            ->assertStatus(422)->assertJsonPath('errors.reason', 'invalid_game');
        $this->assertSame(0, GameSession::query()->count(), 'Une partie refusée ne laisse aucune trace.');
    }

    public function test_a_failed_offline_campaign_game_costs_a_life(): void
    {
        [$first] = $this->world();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/offline/game-sessions', $this->campaignGame($first, correct: false))
            ->assertCreated()->assertJsonPath('data.status', 'failed');

        $this->assertSame(4, (int) UserLife::query()->where('user_id', $user->id)->value('lives'));
    }

    /** @return array{Level, Level} Deux niveaux d'une première ville, plus une seconde ville verrouillée. */
    private function world(): array
    {
        GameWorld::leagues();
        GameWorld::chests();
        $city = $this->city('ville-a', 1);
        $levels = [$this->level($city, 1), $this->level($city, 2)];
        $this->level($this->city('ville-b', 2), 1);

        return $levels;
    }

    private function city(string $slug, int $order): City
    {
        $region = Region::query()->firstOrCreate(['slug' => 'region'], ['name' => 'Région', 'order' => 1, 'is_active' => true]);

        return City::query()->create(['region_id' => $region->id, 'name' => ucfirst($slug), 'slug' => $slug, 'order' => $order, 'is_active' => true]);
    }

    private function level(City $city, int $order): Level
    {
        $level = Level::query()->create([
            'city_id' => $city->id, 'title' => "Niveau {$order}", 'slug' => "{$city->slug}-{$order}",
            'order' => $order, 'passing_score' => 70, 'coins_reward' => 30, 'is_active' => true,
        ]);
        for ($i = 1; $i <= 3; $i++) {
            $question = Question::query()->create(['level_id' => $level->id, 'question_text' => "{$level->slug} q{$i}", 'is_active' => true, 'time_limit' => 20]);
            Answer::query()->create(['question_id' => $question->id, 'answer_text' => 'Bonne', 'is_correct' => true, 'order' => 1]);
            Answer::query()->create(['question_id' => $question->id, 'answer_text' => 'Mauvaise', 'is_correct' => false, 'order' => 2]);
        }

        return $level;
    }

    private function campaignGame(Level $level, bool $correct): array
    {
        return [
            'client_id' => (string) Str::uuid(),
            'level_id' => $level->id,
            'played_at' => now()->subMinutes(30)->toIso8601String(),
            'answers' => $level->questions()->orderBy('id')->get()->map(fn (Question $question): array => [
                'question_id' => $question->id,
                'answer_id' => $question->answers()->where('is_correct', $correct)->value('id'),
                'response_time' => 4,
            ])->all(),
        ];
    }

    /** @return array{Question, Answer, Answer} */
    private function quickQuestion(Category $category, string $text, array $extra = []): array
    {
        $question = Question::query()->create(['category_id' => $category->id, 'question_text' => $text, 'points' => 10, 'is_active' => true] + $extra);

        return [
            $question,
            $question->answers()->create(['answer_text' => 'Correct', 'is_correct' => true, 'order' => 1]),
            $question->answers()->create(['answer_text' => 'Faux', 'is_correct' => false, 'order' => 2]),
        ];
    }

    private function quickGame(array $extra): array
    {
        $category = Category::query()->firstOrCreate(['slug' => 'culture'], ['name' => 'Culture']);
        $questions = collect(range(1, 5))->map(fn (int $i): array => $this->quickQuestion($category, "Q{$i} ".Str::random(4)));

        return [
            'mode' => 'category',
            'category_id' => $category->id,
            'duration_seconds' => 25,
            'answers' => $questions->map(fn (array $q): array => [
                'question_id' => $q[0]->id, 'selected_option_id' => $q[1]->id, 'response_time_seconds' => 5,
            ])->all(),
        ] + $extra;
    }
}
