<?php

namespace Tests\Feature\Api;

use App\Models\Answer;
use App\Models\Category;
use App\Models\City;
use App\Models\GameplaySetting;
use App\Models\GameSession;
use App\Models\Level;
use App\Models\Question;
use App\Models\Region;
use App\Models\User;
use App\Models\UserStreak;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Fixtures\GameWorld;
use Tests\TestCase;

/**
 * Félicitations de fin de partie (unlocked_badges, streak, city_completed) sur les trois fins de partie :
 * partie rapide (POST /api/sessions), Campagne (/v1/game-sessions/{id}/finish), Ligue (/v1/league/games/{id}/finish).
 */
class GameCelebrationTest extends TestCase
{
    private const EMPTY_BADGES = [];

    /** @var Collection<int, Question> */
    private Collection $questions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        // Mercredi : la saison de Ligue court du lundi 7 au dimanche 13 décembre.
        $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00:00'));
        GameplaySetting::query()->create(['key' => 'league_enabled', 'value' => '1']);

        $category = Category::query()->create(['name' => 'Culture', 'slug' => 'culture']);
        $this->questions = collect(range(1, 10))->map(function (int $i) use ($category): Question {
            $question = Question::query()->create(['category_id' => $category->id, 'question_text' => "Question {$i}", 'points' => 10, 'is_active' => true]);
            foreach ([true, false, false, false] as $index => $correct) {
                $question->answers()->create(['answer_text' => "Option {$index}", 'is_correct' => $correct, 'order' => $index + 1]);
            }

            return $question;
        });
    }

    public function test_quick_play_fields_are_present_and_empty_when_the_game_changes_nothing(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->quickGame(1, 2)->assertCreated();

        // Deuxième partie du jour, sans nouveau badge.
        $this->quickGame(1, 2)->assertCreated()
            ->assertJsonPath('data.unlocked_badges', self::EMPTY_BADGES)
            ->assertJsonPath('data.streak', ['current' => 1, 'longest' => 1, 'extended_today' => false])
            ->assertJsonPath('data.city_completed', null)
            // Les champs existants ne bougent pas.
            ->assertJsonPath('data.mode', 'chrono')
            ->assertJsonPath('data.correct_answers', 1)
            ->assertJsonPath('data.total_questions', 2)
            ->assertJsonCount(2, 'data.answers');

        // Partie hors ligne renvoyée après une coupure : déjà enregistrée, rien à fêter une seconde fois.
        $clientId = (string) Str::uuid();
        $this->quickGame(2, 2, ['client_id' => $clientId])->assertCreated()
            ->assertJsonPath('data.unlocked_badges.0.name', 'Sans faute');
        $this->quickGame(2, 2, ['client_id' => $clientId])->assertOk()
            ->assertJsonPath('message', 'Partie déjà enregistrée.')
            ->assertJsonPath('data.unlocked_badges', self::EMPTY_BADGES)
            ->assertJsonPath('data.streak', ['current' => 1, 'longest' => 1, 'extended_today' => false])
            ->assertJsonPath('data.city_completed', null);
    }

    public function test_an_offline_game_played_yesterday_does_not_extend_the_streak_today(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->quickGame(1, 2, ['played_at' => now()->subDay()->toISOString()])
            ->assertCreated()
            ->assertJsonPath('data.streak', ['current' => 1, 'longest' => 1, 'extended_today' => false]);
    }

    public function test_a_badge_is_announced_once_and_stays_earned(): void
    {
        $user = User::factory()->create();
        UserStreak::query()->create(['user_id' => $user->id, 'current_streak' => 2, 'longest_streak' => 2, 'last_played_date' => today()->subDay()]);
        Sanctum::actingAs($user);

        $this->quickGame(1, 2)->assertCreated()->assertJsonPath('data.unlocked_badges', [
            ['id' => 'first_quiz', 'name' => 'Premier quiz', 'description' => 'Première partie terminée'],
            ['id' => 'streak_3', 'name' => 'Série de 3 jours', 'description' => '3 jours de jeu d’affilée'],
        ]);
        $this->quickGame(1, 2)->assertCreated()->assertJsonPath('data.unlocked_badges', self::EMPTY_BADGES);

        // Série cassée : le badge reste acquis sur l'écran des badges…
        $this->travel(3)->days();
        $this->quickGame(1, 2)->assertJsonPath('data.streak.current', 1)->assertJsonPath('data.unlocked_badges', self::EMPTY_BADGES);
        $streakBadge = collect($this->getJson('/api/achievements')->assertOk()->json('data.badges'))->firstWhere('id', 'streak_3');
        $this->assertSame(['unlocked' => true, 'progress' => 3, 'target' => 3], array_intersect_key($streakBadge, array_flip(['unlocked', 'progress', 'target'])));

        // … et n'est pas annoncé de nouveau quand la série revient à 3 jours.
        $this->travel(1)->days();
        $this->quickGame(1, 2)->assertJsonPath('data.streak.current', 2);
        $this->travel(1)->days();
        $this->quickGame(1, 2)->assertJsonPath('data.streak.current', 3)->assertJsonPath('data.unlocked_badges', self::EMPTY_BADGES);
    }

    public function test_a_badge_earned_before_this_feature_is_not_announced(): void
    {
        $user = User::factory()->create();
        // Partie terminée avant l'enregistrement des badges : « Premier quiz » était déjà acquis.
        GameSession::query()->create(['user_id' => $user->id, 'mode' => 'chrono', 'status' => 'completed', 'total_questions' => 2, 'correct_answers' => 1, 'completed_at' => now()->subWeek()]);
        Sanctum::actingAs($user);

        $this->quickGame(1, 2)->assertCreated()->assertJsonPath('data.unlocked_badges', self::EMPTY_BADGES);
        $this->assertDatabaseHas('user_badges', ['user_id' => $user->id, 'badge' => 'first_quiz']);
    }

    public function test_streak_is_extended_only_by_the_first_game_of_the_day_whatever_the_mode(): void
    {
        $user = User::factory()->create();
        UserStreak::query()->create(['user_id' => $user->id, 'current_streak' => 4, 'longest_streak' => 9, 'last_played_date' => today()->subDay()]);
        Sanctum::actingAs($user);

        $this->quickGame(1, 2)->assertJsonPath('data.streak', ['current' => 5, 'longest' => 9, 'extended_today' => true]);
        $this->quickGame(1, 2)->assertJsonPath('data.streak', ['current' => 5, 'longest' => 9, 'extended_today' => false]);

        // Le lendemain, une partie de Ligue ouvre la journée : c'est elle qui prolonge la série.
        $this->travel(1)->days();
        $game = $this->postJson('/api/v1/league/games')->assertCreated()->json('data');
        $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk()
            ->assertJsonPath('data.streak', ['current' => 6, 'longest' => 9, 'extended_today' => true]);
        $this->quickGame(1, 2)->assertJsonPath('data.streak', ['current' => 6, 'longest' => 9, 'extended_today' => false]);
    }

    public function test_league_finish_adds_the_celebration_and_returns_it_again_when_called_twice(): void
    {
        $user = User::factory()->create();
        UserStreak::query()->create(['user_id' => $user->id, 'current_streak' => 2, 'longest_streak' => 2, 'last_played_date' => today()->subDay()]);
        Sanctum::actingAs($user);
        $game = $this->postJson('/api/v1/league/games')->assertCreated()->json('data');

        $first = $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk()
            ->assertJsonPath('data.unlocked_badges', [['id' => 'streak_3', 'name' => 'Série de 3 jours', 'description' => '3 jours de jeu d’affilée']])
            ->assertJsonPath('data.streak', ['current' => 3, 'longest' => 3, 'extended_today' => true])
            ->assertJsonPath('data.city_completed', null)
            ->assertJsonPath('data.total_questions', 10)
            ->json();
        $this->assertSame($first, $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk()->json());

        // Deuxième partie de Ligue du jour : champs présents, rien à fêter.
        $second = $this->postJson('/api/v1/league/games')->assertCreated()->json('data');
        $this->postJson("/api/v1/league/games/{$second['game_id']}/finish")->assertOk()
            ->assertJsonPath('data.unlocked_badges', self::EMPTY_BADGES)
            ->assertJsonPath('data.streak', ['current' => 3, 'longest' => 3, 'extended_today' => false])
            ->assertJsonPath('data.city_completed', null);
    }

    public function test_city_completed_only_when_the_game_finishes_the_last_level_of_the_city(): void
    {
        GameWorld::leagues();
        GameWorld::chests();
        $lagunes = $this->region('lagunes', 1);
        $vallee = $this->region('vallee-du-bandama', 2);
        $bingerville = $this->city($lagunes, 'Bingerville', 1);
        $dabou = $this->city($lagunes, 'Dabou', 2);
        $bouake = $this->city($vallee, 'Bouaké', 1);
        [$bingerville1, $bingerville2] = [$this->level($bingerville, 1), $this->level($bingerville, 2)];
        $dabou1 = $this->level($dabou, 1, boss: true);
        $bouake1 = $this->level($bouake, 1, boss: true);
        Sanctum::actingAs(User::factory()->create());

        // Une étape de Campagne compte comme partie : la première, sans faute, débloque deux badges.
        $this->playLevel($bingerville1)->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.city_completed', null)
            ->assertJsonPath('data.unlocked_badges', [
                ['id' => 'first_quiz', 'name' => 'Premier quiz', 'description' => 'Première partie terminée'],
                ['id' => 'perfect_score', 'name' => 'Sans faute', 'description' => 'Une partie sans aucune erreur'],
            ])
            ->assertJsonPath('data.streak', ['current' => 1, 'longest' => 1, 'extended_today' => true]);
        $this->playLevel($bingerville2)->assertJsonPath('data.city_completed', ['name' => 'Bingerville', 'next_city_name' => 'Dabou'])
            ->assertJsonPath('data.streak.extended_today', false)
            // Les champs existants ne bougent pas.
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.correct_answers', 3)
            ->assertJsonPath('data.rewards.coins', fn ($coins) => is_int($coins));
        // Rejouer le dernier niveau d'une ville déjà terminée ne la fête pas une seconde fois.
        $this->playLevel($bingerville2)->assertJsonPath('data.city_completed', null);

        // Dernière ville de la région : la suivante est la première de la région suivante.
        $this->playLevel($dabou1)->assertJsonPath('data.city_completed', ['name' => 'Dabou', 'next_city_name' => 'Bouaké']);

        // Niveau perdu : la ville n'est pas terminée. Gagné ensuite : dernière ville de la carte.
        $this->playLevel($bouake1, correct: false)->assertJsonPath('data.status', 'failed')->assertJsonPath('data.city_completed', null);
        $this->playLevel($bouake1)->assertJsonPath('data.city_completed', ['name' => 'Bouaké', 'next_city_name' => null]);
    }

    public function test_auth_me_returns_the_player_level(): void
    {
        Sanctum::actingAs(User::factory()->create(['xp_total' => 0, 'pseudo' => 'AwaK']));
        $this->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('data.level', 1)
            ->assertJsonPath('data.pseudo', 'AwaK');

        // Seuils de config/progression.php : 1 000 XP = niveau 3.
        Sanctum::actingAs(User::factory()->create(['xp_total' => 1000]));
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.level', 3);
    }

    /** Partie rapide en chrono : $correct bonnes réponses sur $total questions. */
    private function quickGame(int $correct, int $total, array $extra = []): TestResponse
    {
        return $this->postJson('/api/sessions', [
            'mode' => 'chrono',
            'duration_seconds' => 20,
            'answers' => $this->questions->take($total)->values()->map(fn (Question $question, int $index): array => [
                'question_id' => $question->id,
                'selected_option_id' => $question->answers->firstWhere('is_correct', $index < $correct)->id,
                'response_time_seconds' => 3,
            ])->all(),
            ...$extra,
        ]);
    }

    private function playLevel(Level $level, bool $correct = true): TestResponse
    {
        $session = $this->postJson("/api/v1/levels/{$level->id}/start")->assertCreated()->json('data');
        foreach ($session['questions'] as $question) {
            $this->postJson("/api/v1/game-sessions/{$session['id']}/answer", [
                'question_id' => $question['id'],
                'answer_id' => Answer::query()->where('question_id', $question['id'])->where('is_correct', $correct)->value('id'),
                'response_time' => 3,
            ])->assertOk();
        }

        return $this->postJson("/api/v1/game-sessions/{$session['id']}/finish")->assertOk();
    }

    private function region(string $slug, int $order): Region
    {
        return Region::query()->create(['name' => Str::title($slug), 'slug' => $slug, 'order' => $order, 'is_active' => true]);
    }

    private function city(Region $region, string $name, int $order): City
    {
        return City::query()->create(['region_id' => $region->id, 'name' => $name, 'slug' => Str::slug($name), 'order' => $order, 'is_active' => true]);
    }

    private function level(City $city, int $order, bool $boss = false): Level
    {
        $level = Level::query()->create([
            'city_id' => $city->id,
            'title' => "Niveau {$order}",
            'slug' => "{$city->slug}-niveau-{$order}",
            'order' => $order,
            'passing_score' => 70,
            'is_boss' => $boss,
            'is_active' => true,
        ]);
        for ($i = 1; $i <= 3; $i++) {
            $question = Question::query()->create(['level_id' => $level->id, 'question_text' => "{$level->slug} question {$i}", 'is_active' => true]);
            Answer::query()->create(['question_id' => $question->id, 'answer_text' => 'Bonne', 'is_correct' => true, 'order' => 1]);
            Answer::query()->create(['question_id' => $question->id, 'answer_text' => 'Mauvaise', 'is_correct' => false, 'order' => 2]);
        }

        return $level;
    }
}
