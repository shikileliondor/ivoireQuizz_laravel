<?php

namespace Tests\Feature\Api;

use App\Models\Answer;
use App\Models\Category;
use App\Models\Friendship;
use App\Models\GameplaySetting;
use App\Models\Question;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Mêmes parties et mêmes points sur tous les écrans (PlayerStatsService) : classements général, de la
 * semaine et des amis, statistiques du profil, badges et objectifs. La Ligue compte comme les autres modes.
 */
class PlayerStatsConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    /** @var Collection<int, Question> */
    private Collection $questions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        // Mercredi : la semaine et la saison de Ligue courent du lundi 7 au dimanche 13 décembre.
        $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00:00'));
        GameplaySetting::query()->create(['key' => 'league_enabled', 'value' => '1']);

        $this->category = Category::query()->create(['name' => 'Culture', 'slug' => 'culture']);
        $this->questions = collect(range(1, 12))->map(function (int $i): Question {
            $question = Question::query()->create(['category_id' => $this->category->id, 'question_text' => "Question {$i}", 'points' => 10, 'is_active' => true]);
            foreach ([true, false, false, false] as $index => $correct) {
                $question->answers()->create(['answer_text' => "Option {$index}", 'is_correct' => $correct, 'order' => $index + 1]);
            }

            return $question;
        });
    }

    public function test_a_league_game_counts_on_every_screen_like_the_other_modes(): void
    {
        $me = User::factory()->create();
        $friend = User::factory()->create();
        Friendship::query()->create(['requester_id' => $friend->id, 'receiver_id' => $me->id, 'status' => 'accepted']);
        Sanctum::actingAs($me);

        // Ligue : 4 bonnes réponses immédiates sur 10 (10 points chacune, pas de bonus de temps sans toutes les réponses).
        $this->leagueGame(4)->assertJsonPath('data.league_points', 40);
        // Partie rapide : 1 bonne réponse sur 2 (10 points).
        $this->quickGame(1, 2)->assertCreated();

        $this->getJson('/api/profile/stats')->assertOk()
            ->assertJsonPath('data.total_games_played', 2)
            ->assertJsonPath('data.best_score', 40)
            ->assertJsonPath('data.success_rate', 41.67)
            ->assertJsonPath('data.total_score', 50)
            ->assertJsonPath('data.by_category', [[
                'id' => $this->category->id, 'name' => 'Culture', 'games_played' => 2,
                'correct_answers' => 5, 'total_questions' => 12, 'best_score' => 40, 'success_rate' => 41.67,
            ]]);
        $this->assertSame(2, $me->fresh()->games_played);

        $global = $this->getJson('/api/leaderboard/global')->assertOk()->json('data');
        $this->assertSame([1, 50], [$global['current_user_rank'], $global['current_score']]);
        $this->assertSame([$me->id], array_column($global['leaderboard']['data'], 'id'));
        $this->getJson('/api/leaderboard/weekly')->assertOk()
            ->assertJsonPath('data.current_user_rank', 1)
            ->assertJsonPath('data.weekly_points', 50);

        $achievements = $this->getJson('/api/achievements')->assertOk()->json('data');
        $badges = collect($achievements['badges'])->keyBy('id');
        $this->assertTrue($badges['first_quiz']['unlocked']);
        $this->assertSame(2, $badges['quiz_veteran']['progress']);
        $this->assertSame(2, collect($achievements['objectives'])->firstWhere('id', 'weekly_games')['progress']);

        // L'ami voit le même score dans le classement des amis et dans sa liste d'amis.
        Sanctum::actingAs($friend);
        $friends = $this->getJson('/api/leaderboard/friends')->assertOk()->json('data.leaderboard');
        $this->assertSame([[$me->id, 50, 1], [$friend->id, 0, 2]], array_map(fn (array $row): array => [$row['id'], $row['total_score'], $row['rank']], $friends));
        $this->getJson('/api/friends')->assertOk()->assertJsonPath('data.friends.0.total_score', 50);

        // La semaine suivante : la semaine repart de zéro, le général garde tout.
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00'));
        Sanctum::actingAs($me);
        $this->getJson('/api/leaderboard/weekly')->assertOk()
            ->assertJsonPath('data.weekly_points', 0)
            ->assertJsonPath('data.leaderboard.data', []);
        $this->getJson('/api/leaderboard/global')->assertOk()->assertJsonPath('data.current_score', 50);
        $this->assertSame(0, collect($this->getJson('/api/achievements')->json('data.objectives'))->firstWhere('id', 'weekly_games')['progress']);
    }

    public function test_a_league_game_left_without_any_answer_is_not_a_game(): void
    {
        $me = User::factory()->create();
        Sanctum::actingAs($me);

        $this->leagueGame(0)->assertJsonPath('data.unlocked_badges', []);

        $this->getJson('/api/profile/stats')->assertOk()
            ->assertJsonPath('data.total_games_played', 0)
            ->assertJsonPath('data.success_rate', 0)
            ->assertJsonPath('data.by_category', []);
        $this->assertSame(0, $me->fresh()->games_played);
        $this->assertSame(0, collect($this->getJson('/api/achievements')->json('data.objectives'))->firstWhere('id', 'weekly_games')['progress']);
    }

    public function test_the_profile_returns_the_friend_code_and_the_leaderboard_score(): void
    {
        // Le compteur brut users.total_score n'est plus affiché : partout le score du classement général.
        $me = User::factory()->create(['friend_code' => 'AB12CD', 'total_score' => 999]);
        Sanctum::actingAs($me);
        $this->quickGame(2, 2)->assertCreated();

        $this->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('data.friend_code', 'AB12CD')
            ->assertJsonPath('data.total_score', 20);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.total_score', 20);
        $this->getJson('/api/home')->assertOk()->assertJsonPath('data.user.total_score', 20);
    }

    public function test_a_friend_challenge_counts_as_a_game_but_stays_out_of_the_histories(): void
    {
        $me = User::factory()->create();
        $friend = User::factory()->create();
        Friendship::query()->create(['requester_id' => $me->id, 'receiver_id' => $friend->id, 'status' => 'accepted']);
        Sanctum::actingAs($me);

        $challenge = $this->postJson('/api/challenges', ['opponent_id' => $friend->id, 'category_id' => $this->category->id])->assertCreated()->json('data');
        // 3 bonnes réponses sur 10, à 10 points.
        $this->postJson("/api/challenges/{$challenge['code']}/submit", ['answers' => collect($challenge['questions'])->values()
            ->map(fn (array $question, int $index): array => [
                'question_id' => $question['id'],
                'answer_id' => Answer::query()->where('question_id', $question['id'])->where('is_correct', $index < 3)->value('id'),
                'response_time' => 4,
            ])->all()])->assertOk()->assertJsonPath('data.your_score', 30);

        $this->getJson('/api/profile/stats')->assertOk()
            ->assertJsonPath('data.total_games_played', 1)
            ->assertJsonPath('data.success_rate', 30)
            ->assertJsonPath('data.total_score', 30)
            ->assertJsonPath('data.by_category.0.games_played', 1);
        $this->assertSame(30, $this->getJson('/api/leaderboard/weekly')->json('data.weekly_points'));
        $this->assertTrue(collect($this->getJson('/api/achievements')->json('data.badges'))->firstWhere('id', 'first_quiz')['unlocked']);
        $this->getJson('/api/v1/streak')->assertOk()->assertJsonPath('data.current_streak', 1);
        $this->assertSame(1, $me->fresh()->games_played);

        // L'app ne connaît pas ce mode dans l'historique ni dans la dernière partie de l'accueil.
        $this->getJson('/api/sessions')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/v1/game-sessions/history')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/home')->assertOk()->assertJsonPath('data.last_session', null);
    }

    public function test_league_history_lists_the_games_played(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->leagueGame(0);
        $played = $this->leagueGame(4)->json('data');

        $history = $this->getJson('/api/v1/league/games')->assertOk()->json('data');
        $this->assertSame(1, $history['total'], 'La partie sans réponse n’est pas une partie jouée.');
        $this->assertSame(['game_id', 'finished_at', 'correct_answers', 'total_questions', 'league_points', 'total_points', 'rank_before', 'rank_after', 'group_size', 'timer', 'time_bonus_points', 'remaining_seconds'], array_keys($history['games'][0]));
        $this->assertSame([4, 10, 40], [$history['games'][0]['correct_answers'], $history['games'][0]['total_questions'], $history['games'][0]['league_points']]);
        $this->assertSame($played['total_points'], $history['games'][0]['total_points']);
        $this->assertSame('2026-12-09T12:00:0', substr($history['games'][0]['finished_at'], 0, 18));

        // Toujours lisible si la Ligue est désactivée ensuite.
        GameplaySetting::query()->where('key', 'league_enabled')->update(['value' => '0']);
        $this->getJson('/api/v1/league/games')->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_the_migration_recounts_games_played_with_the_league(): void
    {
        $me = User::factory()->create();
        Sanctum::actingAs($me);
        $this->leagueGame(2);
        $this->quickGame(1, 2)->assertCreated();
        $me->forceFill(['games_played' => 1])->save();

        (require database_path('migrations/2026_12_11_000001_count_league_games_in_games_played.php'))->up();

        $this->assertSame(2, $me->fresh()->games_played);
    }

    /** Partie de Ligue terminée avec $correct bonnes réponses immédiates, les autres questions sans réponse. */
    private function leagueGame(int $correct)
    {
        $game = $this->postJson('/api/v1/league/games')->assertCreated()->json('data');
        foreach (array_slice(array_column($game['questions'], 'id'), 0, $correct) as $id) {
            $this->travel(200)->milliseconds();
            $this->postJson("/api/v1/league/games/{$game['game_id']}/answers", [
                'question_id' => $id,
                'option_id' => Answer::query()->where('question_id', $id)->where('is_correct', true)->value('id'),
                'time_ms' => 0,
            ])->assertOk();
        }

        return $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk();
    }

    /** Partie rapide en chrono dans la catégorie : $correct bonnes réponses sur $total questions. */
    private function quickGame(int $correct, int $total)
    {
        return $this->postJson('/api/sessions', [
            'mode' => 'chrono',
            'category_id' => $this->category->id,
            'duration_seconds' => 20,
            'answers' => $this->questions->take($total)->values()->map(fn (Question $question, int $index): array => [
                'question_id' => $question->id,
                'selected_option_id' => $question->answers->firstWhere('is_correct', $index < $correct)->id,
                'response_time_seconds' => 3,
            ])->all(),
        ]);
    }
}
