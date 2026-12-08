<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Friendship;
use App\Models\GameSession;
use App\Models\GameSessionAnswer;
use App\Models\Level;
use App\Models\Question;
use App\Models\Region;
use App\Models\User;
use App\Models\UserLevelProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Les invités jouent et marquent des points, mais n'entrent au classement qu'une fois leur compte sauvegardé. */
class LeaderboardGuestsTest extends TestCase
{
    use RefreshDatabase;

    private Level $level;

    protected function setUp(): void
    {
        parent::setUp();
        $region = Region::query()->create(['name' => 'Région', 'slug' => 'region', 'order' => 1, 'is_active' => true]);
        $city = City::query()->create(['region_id' => $region->id, 'name' => 'Ville', 'slug' => 'ville', 'order' => 1, 'is_active' => true]);
        $this->level = Level::query()->create(['city_id' => $city->id, 'title' => 'Niveau 1', 'slug' => 'ville-1', 'order' => 1, 'passing_score' => 70, 'is_active' => true]);
    }

    public function test_a_top_scoring_guest_is_in_no_leaderboard_and_ranks_and_pagination_skip_him(): void
    {
        $first = $this->player(300);
        $guest = $this->player(500, guest: true);
        $second = $this->player(200);
        $third = $this->player(100);
        foreach ([$first, $guest] as $friend) {
            Friendship::query()->create(['requester_id' => $second->id, 'receiver_id' => $friend->id, 'status' => 'accepted']);
        }
        Sanctum::actingAs($second);

        foreach (['global' => 'current_score', 'weekly' => 'weekly_points'] as $board => $scoreKey) {
            $data = $this->getJson("/api/leaderboard/{$board}")->assertOk()->json('data');
            $this->assertSame([$first->id, $second->id, $third->id], array_column($data['leaderboard']['data'], 'id'), $board);
            $this->assertSame([1, 2, 3], array_column($data['leaderboard']['data'], 'rank'), $board);
            $this->assertSame(3, $data['leaderboard']['total'], $board);
            $this->assertSame(1, $data['leaderboard']['last_page'], $board);
            $this->assertSame(2, $data['current_user_rank'], $board);
            $this->assertSame(200, (int) $data[$scoreKey], $board);
        }

        $friends = $this->getJson('/api/leaderboard/friends')->assertOk()->json('data.leaderboard');
        $this->assertSame([$first->id, $second->id], array_column($friends, 'id'));
        $this->assertSame([1, 2], array_column($friends, 'rank'));

        $city = $this->getJson("/api/leaderboard/cities/{$this->level->city_id}")->assertOk()->json('data');
        $this->assertNotContains($guest->id, array_column($city['leaderboard']['data'], 'id'));
        $this->assertSame(2, $city['current_user_rank']);
    }

    public function test_a_guest_sees_the_boards_without_a_rank_but_keeps_his_score(): void
    {
        $this->player(300);
        $guest = $this->player(500, guest: true);
        Sanctum::actingAs($guest);

        $global = $this->getJson('/api/leaderboard/global')->assertOk()->json('data');
        $this->assertNull($global['current_user_rank']);
        $this->assertSame(500, $global['current_score']);

        $weekly = $this->getJson('/api/leaderboard/weekly')->assertOk()->json('data');
        $this->assertNull($weekly['current_user_rank']);
        $this->assertSame(500, $weekly['weekly_points']);

        $this->assertSame([], $this->getJson('/api/leaderboard/friends')->assertOk()->json('data.leaderboard'));
        $this->assertNull($this->getJson("/api/leaderboard/cities/{$this->level->city_id}")->json('data.current_user_rank'));
    }

    public function test_once_saved_the_player_enters_the_leaderboard_with_everything_he_earned(): void
    {
        $this->player(300);
        $guest = $this->player(500, guest: true);
        Sanctum::actingAs($guest);

        $this->postJson('/api/v1/auth/guest/save', ['email' => 'invite@test.com', 'password' => 'koffi1'])->assertOk();
        Sanctum::actingAs($guest->fresh());

        $data = $this->getJson('/api/leaderboard/global')->assertOk()->json('data');
        $this->assertSame($guest->id, $data['leaderboard']['data'][0]['id']);
        $this->assertSame(500, (int) $data['leaderboard']['data'][0]['score']);
        $this->assertSame(1, $data['current_user_rank']);
        $this->assertSame(1, $this->getJson('/api/leaderboard/weekly')->json('data.current_user_rank'));
    }

    /** Joueur avec $score points de campagne (classement général) et de la semaine. */
    private function player(int $score, bool $guest = false): User
    {
        $user = User::factory()->create(['total_score' => $score]);
        if ($guest) {
            $user->forceFill(['is_guest' => true, 'email' => null, 'password' => null])->save();
        }
        UserLevelProgress::query()->create(['user_id' => $user->id, 'level_id' => $this->level->id, 'best_score' => $score, 'is_completed' => true]);
        $question = Question::query()->create(['level_id' => $this->level->id, 'question_text' => "Question {$user->id}", 'is_active' => true]);
        $session = GameSession::query()->create([
            'user_id' => $user->id, 'level_id' => $this->level->id, 'city_id' => $this->level->city_id,
            'mode' => 'level', 'status' => 'completed', 'total_questions' => 1, 'finished_at' => now(),
        ]);
        GameSessionAnswer::query()->create(['game_session_id' => $session->id, 'question_id' => $question->id, 'points_earned' => $score, 'is_correct' => true, 'response_time' => 5]);

        return $user->refresh();
    }
}
