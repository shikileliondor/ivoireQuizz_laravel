<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\GameSession;
use App\Models\GameSessionAnswer;
use App\Models\Question;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Fixtures\GameWorld;
use Tests\TestCase;

class LeaderboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_leaderboard_adds_up_the_points_of_every_week_and_reports_personal_rank(): void
    {
        CarbonImmutable::setTestNow('2026-10-22 12:00:00');
        try {
            GameWorld::build();
            // Le compteur users.total_score n'entre plus dans le classement.
            $leader = User::factory()->create(['total_score' => 50]);
            $currentUser = User::factory()->create(['total_score' => 50000]);
            $city = City::query()->where('slug', 'yopougon')->firstOrFail();
            [$first, $second] = Question::query()->whereHas('level', fn ($query) => $query->where('city_id', $city->id))->orderBy('id')->take(2)->get();

            // Semaine du 19 : la même question rejouée compte une fois, avec ses meilleurs points (30).
            $this->recordAnswer($leader, $first, 10, '2026-10-20 12:00:00');
            $this->recordAnswer($leader, $first, 30, '2026-10-21 12:00:00');
            $this->recordAnswer($leader, $second, 15, '2026-10-22 11:00:00');
            // Semaines précédentes : chaque semaine s'ajoute, même pour une question déjà jouée.
            $this->recordAnswer($leader, $second, 100, '2026-10-18 12:00:00');
            $this->recordAnswer($leader, $first, 10, '2026-10-12 12:00:00');
            $this->recordAnswer($currentUser, $first, 20, '2026-10-22 10:00:00');

            Sanctum::actingAs($currentUser);
            $payload = $this->getJson('/api/leaderboard/global')->assertOk()->json('data');

            $this->assertSame([$leader->id, $currentUser->id], array_column($payload['leaderboard']['data'], 'id'));
            $this->assertSame([155, 20], array_map('intval', array_column($payload['leaderboard']['data'], 'score')));
            $this->assertSame(2, $payload['current_user_rank']);
            $this->assertSame(20, $payload['current_score']);
            // Cette semaine : la part de la semaine en cours du classement général.
            $this->assertSame(45, (int) $this->getJson('/api/leaderboard/weekly')->json('data.leaderboard.data.0.score'));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_players_without_points_are_left_out_and_share_the_rank_after_the_others(): void
    {
        GameWorld::build();
        $scorer = User::factory()->create();
        [$early, $late] = User::factory()->count(2)->create();
        $question = Question::query()->whereNotNull('level_id')->orderBy('id')->firstOrFail();
        $this->recordAnswer($scorer, $question, 40, now()->toDateTimeString());

        foreach ([$early, $late] as $user) {
            Sanctum::actingAs($user);
            foreach (['global' => 'current_score', 'weekly' => 'weekly_points'] as $board => $scoreKey) {
                $data = $this->getJson("/api/leaderboard/{$board}")->assertOk()->json('data');
                $this->assertSame([$scorer->id], array_column($data['leaderboard']['data'], 'id'), $board);
                // Sans point, l'ancienneté du compte ne départage plus : tous deux 2es.
                $this->assertSame(2, $data['current_user_rank'], $board);
                $this->assertSame(0, (int) $data[$scoreKey], $board);
            }
        }
    }

    public function test_weekly_leaderboard_counts_each_stable_question_once_and_resets_by_week(): void
    {
        CarbonImmutable::setTestNow('2026-10-22 12:00:00');
        try {
            GameWorld::build();
            $leader = User::factory()->create();
            $currentUser = User::factory()->create();
            $city = City::query()->where('slug', 'yopougon')->firstOrFail();
            $questions = Question::query()->whereHas('level', fn ($query) => $query->where('city_id', $city->id))->orderBy('id')->take(2)->get();
            $firstQuestion = $questions[0];
            $secondQuestion = $questions[1];
            $version = Question::query()->create([
                'level_id' => $firstQuestion->level_id,
                'category_id' => $firstQuestion->category_id,
                'source_key' => $firstQuestion->source_key,
                'source_version' => 2,
                'content_hash' => str_repeat('a', 64),
                'question_text' => $firstQuestion->question_text.' version 2',
                'type' => 'text',
                'difficulty' => $firstQuestion->difficulty,
                'points' => $firstQuestion->points,
                'is_active' => true,
            ]);

            $this->recordAnswer($leader, $firstQuestion, 10, '2026-10-20 12:00:00');
            $this->recordAnswer($leader, $version, 30, '2026-10-21 12:00:00');
            $this->recordAnswer($leader, $secondQuestion, 15, '2026-10-22 11:00:00');
            $this->recordAnswer($leader, $secondQuestion, 100, '2026-10-18 12:00:00');
            $this->recordAnswer($currentUser, $firstQuestion, 20, '2026-10-22 10:00:00');

            Sanctum::actingAs($currentUser);
            $payload = $this->getJson('/api/leaderboard/weekly')->assertOk()->json('data');

            $this->assertSame('2026-10-19', $payload['week_start']);
            $this->assertSame('2026-10-25', $payload['week_end']);
            $this->assertSame($leader->id, $payload['leaderboard']['data'][0]['id']);
            $this->assertSame(45, (int) $payload['leaderboard']['data'][0]['score']);
            $this->assertSame(2, $payload['current_user_rank']);
            $this->assertSame(20, $payload['weekly_points']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    private function recordAnswer(User $user, Question $question, int $points, string $finishedAt): void
    {
        $city = $question->level->city;
        $session = GameSession::query()->create([
            'user_id' => $user->id,
            'region_id' => $city->region_id,
            'city_id' => $city->id,
            'level_id' => $question->level_id,
            'mode' => 'level',
            'status' => 'completed',
            'total_questions' => 1,
            'finished_at' => $finishedAt,
        ]);
        GameSessionAnswer::query()->create([
            'game_session_id' => $session->id,
            'question_id' => $question->id,
            'points_earned' => $points,
            'is_correct' => true,
            'response_time' => 8,
        ]);
    }
}
