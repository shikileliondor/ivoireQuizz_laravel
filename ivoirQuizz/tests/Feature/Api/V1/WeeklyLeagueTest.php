<?php

namespace Tests\Feature\Api\V1;

use App\Enums\LeagueDivision;
use App\Models\Answer;
use App\Models\Category;
use App\Models\GameplaySetting;
use App\Models\Question;
use App\Models\User;
use App\Models\WeeklyLeagueGame;
use App\Models\WeeklyLeagueGroup;
use App\Models\WeeklyLeaguePlayer;
use App\Models\WeeklyLeagueSeason;
use App\Services\League\LeagueSeasonService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Mode Ligue : groupes de la semaine, points vérifiés par le serveur, classement et fin de saison. */
class WeeklyLeagueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        // Mercredi : la saison court du lundi 7 au dimanche 13 décembre 23:59:59.
        $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00:00'));
        GameplaySetting::query()->create(['key' => 'league_enabled', 'value' => '1']);
        $this->questionBank(12);
    }

    public function test_first_game_of_the_week_places_the_player_and_the_31st_player_opens_a_second_group(): void
    {
        $users = User::factory()->count(31)->create();
        foreach ($users as $user) {
            Sanctum::actingAs($user);
            $this->postJson('/api/v1/league/games')->assertCreated();
        }
        // Une deuxième partie dans la semaine ne change pas de groupe.
        Sanctum::actingAs($users[0]);
        $this->postJson('/api/v1/league/games')->assertCreated();

        $groups = WeeklyLeagueGroup::query()->withCount('players')->orderBy('id')->get();
        $this->assertSame([30, 1], $groups->pluck('players_count')->all());
        $this->assertSame([LeagueDivision::Bronze, LeagueDivision::Bronze], $groups->pluck('division')->all());
        $this->assertSame(31, WeeklyLeaguePlayer::query()->count());
        $this->assertSame($groups[1]->id, WeeklyLeaguePlayer::query()->where('user_id', $users[30]->id)->value('group_id'));

        $data = $this->getJson('/api/v1/league')->assertOk()->json('data');
        $this->assertSame(['key' => 'bronze', 'name' => 'Bronze', 'level' => 1], $data['division']);
        $this->assertSame('2026-12-13T23:59:59Z', $data['season']['ends_at']);
        $this->assertSame($groups[0]->id, $data['group']['id']);
        $this->assertSame(30, $data['group']['size']);
        // Groupe complet en Bronze : 7 montées, personne ne descend.
        $this->assertSame([7, 0], [$data['group']['promotion_count'], $data['group']['relegation_count']]);
        $this->assertCount(30, $data['group']['players']);
        $this->assertSame(range(1, 30), array_column($data['group']['players'], 'rank'));
        $this->assertSame(['user_id', 'pseudo', 'points', 'rank', 'is_me'], array_keys($data['group']['players'][0]));
        $this->assertSame(['points' => 0, 'rank' => 1], $data['me']);
        $this->assertNull($data['last_season_result']);
    }

    public function test_league_is_empty_until_the_first_game_of_the_week(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/league')->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.division', ['key' => 'bronze', 'name' => 'Bronze', 'level' => 1])
            ->assertJsonPath('data.group', null)
            ->assertJsonPath('data.me', null)
            ->assertJsonPath('data.last_season_result', null);
        $this->assertSame(0, WeeklyLeaguePlayer::query()->count(), 'Consulter la Ligue n’inscrit personne.');
    }

    public function test_a_new_game_never_reveals_the_right_answer(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/v1/league/games')->assertCreated();
        $data = $response->json('data');

        $this->assertSame(['game_id', 'seconds_per_question', 'questions'], array_keys($data));
        $this->assertSame(10, $data['seconds_per_question']);
        $this->assertCount(10, $data['questions']);
        $this->assertSame(['id', 'text', 'image_url', 'options'], array_keys($data['questions'][0]));
        $this->assertSame(['id', 'text'], array_keys($data['questions'][0]['options'][0]));
        $this->assertStringNotContainsString('is_correct', $response->getContent());
    }

    public function test_points_reward_right_and_fast_answers_only_within_the_time_limit(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $game = $this->postJson('/api/v1/league/games')->assertCreated()->json('data');
        $q = array_column($game['questions'], 'id');

        // Bonne réponse en 4,2 s sur 10 : 10 points + bonus 5 × 5,8/10 = 2,9, arrondi à 3.
        $this->travel(4300)->milliseconds();
        $this->answer($game, $q[0], $this->right($q[0]), 4200)->assertOk()
            ->assertExactJson(['success' => true, 'message' => 'Réponse enregistrée.', 'data' => ['is_correct' => true, 'correct_option_id' => $this->right($q[0]), 'points_earned' => 13]]);
        // Réponse immédiate : bonus complet.
        $this->travel(500)->milliseconds();
        $this->answer($game, $q[1], $this->right($q[1]), 0)->assertJsonPath('data.points_earned', 15);
        // Temps dépassé : réponse fausse, 0 point.
        $this->travel(10500)->milliseconds();
        $this->answer($game, $q[2], $this->right($q[2]), 10001)->assertJsonPath('data.is_correct', false)->assertJsonPath('data.points_earned', 0);
        // Mauvaise option : la bonne est révélée après coup.
        $this->travel(2)->seconds();
        $this->answer($game, $q[3], $this->wrong($q[3]), 1500)
            ->assertJsonPath('data.is_correct', false)->assertJsonPath('data.correct_option_id', $this->right($q[3]))->assertJsonPath('data.points_earned', 0);
        // Temps écoulé sans réponse.
        $this->travel(10)->seconds();
        $this->answer($game, $q[4], null, 10000)->assertJsonPath('data.is_correct', false)->assertJsonPath('data.points_earned', 0);
        // Le serveur a mesuré 30 s depuis la réponse précédente : temps annoncé incohérent, 0 point.
        $this->travel(30)->seconds();
        $this->answer($game, $q[5], $this->right($q[5]), 3000)->assertJsonPath('data.points_earned', 0);
        // L'app annonce 5 s alors que le serveur n'en a mesuré qu'une : 0 point.
        $this->travel(1)->seconds();
        $this->answer($game, $q[6], $this->right($q[6]), 5000)->assertJsonPath('data.points_earned', 0);

        $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk()
            ->assertJsonPath('data.league_points', 28)
            ->assertJsonPath('data.total_points', 28)
            ->assertJsonPath('data.total_questions', 10);
    }

    public function test_a_question_is_answered_once_and_answers_are_validated(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $game = $this->postJson('/api/v1/league/games')->json('data');
        [$first, $second] = array_column($game['questions'], 'id');
        $this->travel(2)->seconds();

        $this->answer($game, $first, $this->right($first), 1000)->assertOk();
        $this->answer($game, $first, $this->right($first), 1000)->assertStatus(409)->assertJsonPath('errors.reason', 'already_answered');
        $this->assertSame(1, (int) WeeklyLeaguePlayer::query()->count());

        $outside = Question::query()->whereNotIn('id', array_column($game['questions'], 'id'))->value('id');
        $this->answer($game, $outside, $this->right($outside), 1000)->assertStatus(422)->assertJsonValidationErrors('question_id');
        $this->answer($game, $second, $this->right($first), 1000)->assertStatus(422)->assertJsonValidationErrors('option_id');
        $this->postJson("/api/v1/league/games/{$game['game_id']}/answers", ['question_id' => $second])->assertStatus(422)->assertJsonValidationErrors('time_ms');
    }

    public function test_finish_reports_the_rank_before_and_after_and_can_be_called_twice(): void
    {
        [$leader, $second, $me] = User::factory()->count(3)->create();
        foreach ([$leader, $second] as $user) {
            Sanctum::actingAs($user);
            $this->postJson('/api/v1/league/games')->assertCreated();
        }
        WeeklyLeaguePlayer::query()->where('user_id', $leader->id)->update(['points' => 100]);
        WeeklyLeaguePlayer::query()->where('user_id', $second->id)->update(['points' => 50]);

        Sanctum::actingAs($me);
        $game = $this->postJson('/api/v1/league/games')->json('data');
        // 4 bonnes réponses immédiates (15 points chacune), 6 questions sans réponse comptées fausses.
        foreach (array_slice(array_column($game['questions'], 'id'), 0, 4) as $id) {
            $this->travel(200)->milliseconds();
            $this->answer($game, $id, $this->right($id), 0)->assertJsonPath('data.points_earned', 15);
        }

        $result = $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk()
            ->assertExactJson(['success' => true, 'message' => 'Partie de Ligue terminée.', 'data' => [
                'correct_answers' => 4, 'total_questions' => 10, 'league_points' => 60, 'total_points' => 60,
                'rank_before' => 3, 'rank_after' => 2, 'group_size' => 3,
                // Une partie de Ligue jouée compte comme les autres : c'est sa première partie.
                'unlocked_badges' => [['id' => 'first_quiz', 'name' => 'Premier quiz', 'description' => 'Première partie terminée']],
                'streak' => ['current' => 1, 'longest' => 1, 'extended_today' => true], 'city_completed' => null,
            ]])->json();
        $this->assertSame($result, $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk()->json());
        $this->assertSame(60, (int) WeeklyLeaguePlayer::query()->where('user_id', $me->id)->value('points'), 'Payée une seule fois.');
        $this->answer($game, $game['questions'][9]['id'], $this->right($game['questions'][9]['id']), 0)
            ->assertStatus(409)->assertJsonPath('errors.reason', 'game_finished');

        $this->getJson('/api/v1/league')->assertOk()
            ->assertJsonPath('data.me', ['points' => 60, 'rank' => 2])
            ->assertJsonPath('data.group.players.1.is_me', true)
            ->assertJsonPath('data.group.players.0.points', 100)
            // Groupe de 3 : 7 × 3 / 30 = 0,7, arrondi à 0, relevé à 1 montée.
            ->assertJsonPath('data.group.promotion_count', 1)
            ->assertJsonPath('data.group.relegation_count', 0);
    }

    public function test_a_game_of_another_player_or_unknown_is_not_found(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $game = $this->postJson('/api/v1/league/games')->json('data');
        $question = $game['questions'][0]['id'];

        Sanctum::actingAs(User::factory()->create());
        $this->answer($game, $question, $this->right($question), 1000)->assertNotFound();
        $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertNotFound();
        $this->postJson('/api/v1/league/games/999999/finish')->assertNotFound();
    }

    public function test_season_end_promotes_and_relegates_within_division_bounds_and_reduces_small_groups(): void
    {
        $season = app(LeagueSeasonService::class)->current();
        $bronze = $this->group($season, LeagueDivision::Bronze, range(300, 10, -10));
        $silver = $this->group($season, LeagueDivision::Silver, range(300, 10, -10));
        $diamond = $this->group($season, LeagueDivision::Diamond, range(300, 10, -10));
        // 10 joueurs sur 30 places : 7 × 10/30 = 2 montées, 5 × 10/30 = 1 descente.
        $gold = $this->group($season, LeagueDivision::Gold, [100, 90, 80, 80, 60, 50, 40, 30, 20, 10]);
        // Égalité à 80 : le 4e inscrit a atteint ce total avant le 3e, il passe devant.
        $gold[3]->update(['points_reached_at' => now()->subHours(5)]);
        $pair = $this->group($season, LeagueDivision::Silver, [20, 10]);

        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:01:00'));
        $this->artisan('league:close-seasons')->assertSuccessful();

        $this->assertSame(array_merge(array_fill(0, 7, 'promoted'), array_fill(0, 23, 'stayed')), $this->outcomes($bronze));
        $this->assertSame(array_merge(array_fill(0, 7, 'promoted'), array_fill(0, 18, 'stayed'), array_fill(0, 5, 'relegated')), $this->outcomes($silver));
        $this->assertSame(array_merge(array_fill(0, 25, 'stayed'), array_fill(0, 5, 'relegated')), $this->outcomes($diamond));
        $this->assertSame(['promoted', 'promoted', 'stayed', 'stayed', 'stayed', 'stayed', 'stayed', 'stayed', 'stayed', 'relegated'], $this->outcomes($gold));
        $this->assertSame([1, 2, 4, 3], $gold->take(4)->map(fn (WeeklyLeaguePlayer $player) => $player->fresh()->final_rank)->all());
        $this->assertSame(['promoted', 'stayed'], $this->outcomes($pair));

        $this->assertSame(LeagueDivision::Silver, $bronze[0]->fresh()->to_division);
        $this->assertSame(LeagueDivision::Gold, $silver[0]->fresh()->to_division);
        $this->assertSame(LeagueDivision::Bronze, $silver[29]->fresh()->to_division);
        $this->assertSame(LeagueDivision::Diamond, $diamond[0]->fresh()->to_division);
        $this->assertSame(LeagueDivision::Gold, $diamond[29]->fresh()->to_division);
        $this->assertSame(['status' => 'closed', 'closed_by' => 'schedule'], $season->fresh()->only(['status', 'closed_by']));

        // La semaine suivante : nouvelle division, résultat de la saison passée, pas encore de groupe.
        Sanctum::actingAs($bronze[2]->user);
        $this->getJson('/api/v1/league')->assertOk()
            ->assertJsonPath('data.division', ['key' => 'silver', 'name' => 'Argent', 'level' => 2])
            ->assertJsonPath('data.season.ends_at', '2026-12-20T23:59:59Z')
            ->assertJsonPath('data.group', null)
            ->assertJsonPath('data.me', null)
            ->assertJsonPath('data.last_season_result', [
                'season_id' => $season->id, 'outcome' => 'promoted',
                'from_division' => ['key' => 'bronze', 'name' => 'Bronze', 'level' => 1],
                'to_division' => ['key' => 'silver', 'name' => 'Argent', 'level' => 2],
                'rank' => 3,
            ]);
        // Sa première partie le place dans un groupe Argent.
        $this->postJson('/api/v1/league/games')->assertCreated();
        $this->assertSame(LeagueDivision::Silver, WeeklyLeagueGroup::query()->latest('id')->first()->division);
    }

    public function test_a_game_left_open_counts_its_answers_when_the_season_closes(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $game = $this->postJson('/api/v1/league/games')->json('data');
        $id = $game['questions'][0]['id'];
        $this->travel(1)->seconds();
        $this->answer($game, $id, $this->right($id), 0)->assertJsonPath('data.points_earned', 15);

        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:03:00'));
        $this->artisan('league:close-seasons')->assertSuccessful();

        $this->assertSame(WeeklyLeagueGame::FINISHED, WeeklyLeagueGame::query()->value('status'));
        $player = WeeklyLeaguePlayer::query()->where('user_id', $user->id)->first();
        $this->assertSame([15, 1, 'stayed'], [$player->points, $player->final_rank, $player->outcome]);
        $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk()->assertJsonPath('data.league_points', 15);
    }

    public function test_guests_and_a_disabled_league_are_refused(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_guest' => true, 'email' => null]));
        $this->getJson('/api/v1/league')->assertForbidden()->assertJsonPath('errors.reason', 'guest_account');
        $this->postJson('/api/v1/league/games')->assertForbidden()->assertJsonPath('errors.reason', 'guest_account');

        GameplaySetting::query()->where('key', 'league_enabled')->update(['value' => '0']);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/league')->assertForbidden()->assertJsonPath('success', false)->assertJsonPath('errors.reason', 'league_disabled');
        $this->postJson('/api/v1/league/games')->assertForbidden()->assertJsonPath('errors.reason', 'league_disabled');
        $this->postJson('/api/v1/league/games/1/finish')->assertForbidden()->assertJsonPath('errors.reason', 'league_disabled');
        $this->getJson('/api/v1/app-config')->assertOk()->assertJsonPath('data.league_enabled', false);

        GameplaySetting::query()->where('key', 'league_enabled')->update(['value' => '1']);
        $this->getJson('/api/v1/app-config')->assertOk()->assertJsonPath('data.league_enabled', true);
        $this->getJson('/api/v1/league')->assertOk();
    }

    private function answer(array $game, int $questionId, ?int $optionId, int $timeMs)
    {
        return $this->postJson("/api/v1/league/games/{$game['game_id']}/answers", ['question_id' => $questionId, 'option_id' => $optionId, 'time_ms' => $timeMs]);
    }

    private function right(int $questionId): int
    {
        return (int) Answer::query()->where('question_id', $questionId)->where('is_correct', true)->value('id');
    }

    private function wrong(int $questionId): int
    {
        return (int) Answer::query()->where('question_id', $questionId)->where('is_correct', false)->value('id');
    }

    private function questionBank(int $count): void
    {
        $category = Category::query()->create(['name' => 'Culture', 'slug' => 'culture']);
        for ($i = 1; $i <= $count; $i++) {
            $question = Question::query()->create(['category_id' => $category->id, 'question_text' => "Question {$i}", 'points' => 10, 'is_active' => true]);
            foreach ([true, false, false, false] as $index => $correct) {
                $question->answers()->create(['answer_text' => "Option {$index}", 'is_correct' => $correct, 'order' => $index + 1]);
            }
        }
    }

    /** Groupe complet ou non, joueurs dans l'ordre d'arrivée à leur total (le premier de la liste en premier). */
    private function group(WeeklyLeagueSeason $season, LeagueDivision $division, array $points, int $size = 30): Collection
    {
        $group = WeeklyLeagueGroup::query()->create(['season_id' => $season->id, 'division' => $division, 'size' => $size]);

        return collect($points)->values()->map(fn (int $total, int $index) => WeeklyLeaguePlayer::query()->create([
            'season_id' => $season->id,
            'group_id' => $group->id,
            'user_id' => User::factory()->create()->id,
            'division' => $division,
            'points' => $total,
            'points_reached_at' => now()->subMinutes(100 - $index),
        ]));
    }

    private function outcomes(Collection $players): array
    {
        return $players->map(fn (WeeklyLeaguePlayer $player) => $player->fresh()->outcome)->all();
    }
}
