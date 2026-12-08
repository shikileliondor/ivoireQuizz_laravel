<?php

namespace Tests\Feature\Api\V1;

use App\Models\Answer;
use App\Models\City;
use App\Models\GameplaySetting;
use App\Models\Level;
use App\Models\Question;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Fixtures\GameWorld;
use Tests\TestCase;

/** Interrupteur « Campagne visible » : réglé dans l'admin, lu par l'app sur GET /api/v1/app-config. */
class AppConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_config_is_public_and_shows_the_campaign_by_default(): void
    {
        $response = $this->getJson('/api/v1/app-config')->assertOk()
            ->assertExactJson([
                'success' => true,
                'message' => "Configuration de l'application",
                'data' => ['campaign_enabled' => true, 'league_enabled' => false],
            ])
            // Un vrai booléen, jamais "1" ou 1.
            ->assertJsonPath('data.campaign_enabled', true);

        $this->assertStringContainsString('"campaign_enabled":true', $response->getContent());
    }

    public function test_admin_switch_hides_then_shows_the_campaign(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get(route('admin.gameplay.edit'))->assertOk()->assertSee('Campagne visible');

        // Case décochée : le formulaire envoie le champ caché « 0 ».
        $this->actingAs($admin)->put(route('admin.gameplay.update'), $this->settingsForm(['campaign_enabled' => '0']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson('/api/v1/app-config')->assertOk()->assertJsonPath('data.campaign_enabled', false);

        $this->actingAs($admin)->put(route('admin.gameplay.update'), $this->settingsForm(['campaign_enabled' => '1']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson('/api/v1/app-config')->assertOk()->assertJsonPath('data.campaign_enabled', true);

        // Le réglage ne rejoint pas les règles copiées dans chaque partie et renvoyées avec elle.
        $this->assertArrayNotHasKey('campaign_enabled', GameplaySetting::snapshot());
    }

    public function test_hidden_campaign_still_accepts_and_pays_offline_games(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $level = $this->campaignLevel();
        GameplaySetting::query()->create(['key' => 'campaign_enabled', 'value' => '0']);
        $user = User::factory()->create(['coins' => 0]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/offline/game-sessions', [
            'client_id' => (string) Str::uuid(),
            'level_id' => $level->id,
            'played_at' => now()->subMinutes(30)->toIso8601String(),
            'answers' => $level->questions()->orderBy('id')->get()->map(fn (Question $question): array => [
                'question_id' => $question->id,
                'answer_id' => $question->answers()->where('is_correct', true)->value('id'),
                'response_time' => 4,
            ])->all(),
        ])->assertCreated()->assertJsonPath('data.status', 'completed');

        $this->assertGreaterThan(0, (int) $user->fresh()->coins);
        $this->assertDatabaseHas('user_level_progress', ['user_id' => $user->id, 'level_id' => $level->id, 'is_completed' => true]);
    }

    public function test_a_campaign_game_started_before_hiding_can_still_be_finished(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $level = $this->campaignLevel();
        Sanctum::actingAs(User::factory()->create());

        $session = $this->postJson("/api/v1/levels/{$level->id}/start")->assertCreated()->json('data');
        GameplaySetting::query()->create(['key' => 'campaign_enabled', 'value' => '0']);

        foreach ($session['questions'] as $question) {
            $this->postJson("/api/v1/game-sessions/{$session['id']}/answer", [
                'question_id' => $question['id'],
                'answer_id' => Answer::query()->where('question_id', $question['id'])->where('is_correct', true)->value('id'),
                'response_time' => 3,
            ])->assertOk();
        }
        $this->postJson("/api/v1/game-sessions/{$session['id']}/finish")->assertOk()->assertJsonPath('data.status', 'completed');
    }

    /** Première étape (débloquée) de la première ville : 3 questions, 30 pièces à la clé. */
    private function campaignLevel(): Level
    {
        GameWorld::leagues();
        GameWorld::chests();
        $region = Region::query()->create(['name' => 'Région', 'slug' => 'region', 'order' => 1, 'is_active' => true]);
        $city = City::query()->create(['region_id' => $region->id, 'name' => 'Ville', 'slug' => 'ville', 'order' => 1, 'is_active' => true]);
        $level = Level::query()->create([
            'city_id' => $city->id, 'title' => 'Niveau 1', 'slug' => 'ville-1',
            'order' => 1, 'passing_score' => 70, 'coins_reward' => 30, 'is_active' => true,
        ]);
        for ($i = 1; $i <= 3; $i++) {
            $question = Question::query()->create(['level_id' => $level->id, 'question_text' => "Question {$i}", 'is_active' => true, 'time_limit' => 20]);
            Answer::query()->create(['question_id' => $question->id, 'answer_text' => 'Bonne', 'is_correct' => true, 'order' => 1]);
            Answer::query()->create(['question_id' => $question->id, 'answer_text' => 'Mauvaise', 'is_correct' => false, 'order' => 2]);
        }

        return $level;
    }

    /** Formulaire complet de la page « Pièces et mode Chrono », valeurs par défaut. */
    private function settingsForm(array $overrides): array
    {
        $form = collect(config('gameplay.defaults'))->map(fn ($value) => is_bool($value) ? ($value ? '1' : '0') : $value)->all();

        return $overrides + $form;
    }
}
