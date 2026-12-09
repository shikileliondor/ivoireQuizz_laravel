<?php

namespace Tests\Feature\Admin;

use App\Enums\LeagueDivision;
use App\Models\User;
use App\Models\WeeklyLeagueGroup;
use App\Models\WeeklyLeaguePlayer;
use App\Models\WeeklyLeagueSeason;
use App\Services\League\LeagueSeasonService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/** Page admin « Ligue » : réglages, saison en cours, détail d'un groupe, clôture manuelle et historique. */
class AdminWeeklyLeagueTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00:00'));
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    public function test_league_page_shows_settings_current_season_groups_and_history(): void
    {
        $this->actingAs($this->admin)->get(route('admin.league.index'))->assertOk()
            ->assertSee('Ligue visible')->assertSee('Aucune saison en cours');
        $this->actingAs($this->admin)->post(route('admin.league.close'))->assertSessionHas('error');

        $players = $this->silverGroup(app(LeagueSeasonService::class)->current(), 12);
        $group = $players[0]->group;

        $this->actingAs($this->admin)->get(route('admin.league.index'))->assertOk()
            ->assertSee('Clôturer la saison maintenant')->assertSee('Cette action est irréversible')
            ->assertSee('Argent')->assertSee('#'.$group->id)->assertSee('12 / 30');
        $this->actingAs($this->admin)->get(route('admin.league.groups.show', $group))->assertOk()
            ->assertSeeInOrder([$players[0]->user->publicName(), $players[1]->user->publicName()])
            ->assertSee('Montée')->assertSee('Descente');

        $this->actingAs($this->admin)->post(route('admin.league.close'))->assertRedirect(route('admin.league.index'))->assertSessionHas('success');

        $this->actingAs($this->admin)->get(route('admin.league.index'))->assertOk()->assertSee('Saisons passées')->assertSee('bouton admin');
        $this->actingAs($this->admin)->get(route('admin.league.seasons.show', $group->season_id))->assertOk()->assertSee('#'.$group->id);
        $this->actingAs($this->admin)->get(route('admin.league.groups.show', $group))->assertOk()->assertSee('Promu → Or')->assertSee('Relégué → Bronze');
    }

    public function test_admin_saves_league_settings_and_switches_the_league_on_and_off(): void
    {
        $form = [
            'league_enabled' => '1', 'league_group_size' => 20, 'league_promotion_count' => 5, 'league_relegation_count' => 3,
            'league_questions_per_game' => 12, 'league_start_seconds' => 15, 'league_bonus_seconds' => 4, 'league_points_per_correct' => 20, 'league_points_per_second' => 2,
            'league_hint_pause_seconds' => 3,
        ];
        $this->actingAs($this->admin)->put(route('admin.league.settings'), $form)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('gameplay_settings', ['key' => 'league_group_size', 'value' => '20']);
        $this->assertDatabaseHas('gameplay_settings', ['key' => 'league_start_seconds', 'value' => '15']);
        $this->assertDatabaseHas('gameplay_settings', ['key' => 'league_bonus_seconds', 'value' => '4']);
        $this->assertDatabaseHas('gameplay_settings', ['key' => 'league_points_per_second', 'value' => '2']);
        $this->assertDatabaseHas('gameplay_settings', ['key' => 'league_hint_pause_seconds', 'value' => '3']);
        $this->getJson('/api/v1/app-config')->assertJsonPath('data.league_enabled', true);

        $this->actingAs($this->admin)->put(route('admin.league.settings'), ['league_enabled' => '0'] + $form)->assertSessionHasNoErrors();
        $this->getJson('/api/v1/app-config')->assertJsonPath('data.league_enabled', false);

        // Plus de montées et descentes que de places : refusé.
        $this->actingAs($this->admin)->put(route('admin.league.settings'), ['league_promotion_count' => 15, 'league_relegation_count' => 6] + $form)
            ->assertSessionHasErrors('league_relegation_count');
        $this->assertDatabaseHas('gameplay_settings', ['key' => 'league_promotion_count', 'value' => '5']);
    }

    public function test_close_button_gives_the_same_results_as_the_scheduled_task(): void
    {
        $seasons = app(LeagueSeasonService::class);

        // Semaine 1 : clôturée par la tâche planifiée après dimanche 23:59:59.
        $first = $this->silverGroup($seasons->current(), 12);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:01:00'));
        $this->artisan('league:close-seasons')->assertSuccessful();

        // Semaine 2 : même classement, clôturé par le bouton admin un mercredi.
        $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00:00'));
        $second = $this->silverGroup($seasons->current(), 12);
        $this->actingAs($this->admin)->post(route('admin.league.close'))->assertRedirect(route('admin.league.index'))->assertSessionHas('success');

        // 12 joueurs sur 30 places en Argent : 7 × 12/30 = 2 montées, 5 × 12/30 = 2 descentes.
        $expected = collect(range(1, 12))->map(fn (int $rank): array => [
            'final_rank' => $rank,
            'outcome' => $rank <= 2 ? 'promoted' : ($rank > 10 ? 'relegated' : 'stayed'),
            'to_division' => $rank <= 2 ? 'gold' : ($rank > 10 ? 'bronze' : 'silver'),
        ])->all();
        $this->assertSame($expected, $this->results($first));
        $this->assertSame($this->results($first), $this->results($second));
        $this->assertSame(['schedule', 'admin'], WeeklyLeagueSeason::query()->where('status', 'closed')->orderBy('id')->pluck('closed_by')->all());

        // La semaine continue : une nouvelle saison prend le relais jusqu'à dimanche soir.
        $next = WeeklyLeagueSeason::query()->where('status', 'active')->sole();
        $this->assertSame('2026-12-14#2', $next->key);
        $this->assertSame('2026-12-20 23:59:59', $next->ends_at->format('Y-m-d H:i:s'));
    }

    /** Groupe Argent incomplet, joueurs classés dans l'ordre de la liste (points décroissants). */
    private function silverGroup(WeeklyLeagueSeason $season, int $count): Collection
    {
        $group = WeeklyLeagueGroup::query()->create(['season_id' => $season->id, 'division' => LeagueDivision::Silver, 'size' => 30]);

        return collect(range(1, $count))->map(fn (int $rank) => WeeklyLeaguePlayer::query()->create([
            'season_id' => $season->id,
            'group_id' => $group->id,
            'user_id' => User::factory()->create()->id,
            'division' => LeagueDivision::Silver,
            'points' => 500 - 10 * $rank,
            'points_reached_at' => now()->subHour(),
        ]));
    }

    private function results(Collection $players): array
    {
        return $players->map(function (WeeklyLeaguePlayer $player): array {
            $player->refresh();

            return ['final_rank' => $player->final_rank, 'outcome' => $player->outcome, 'to_division' => $player->to_division->value];
        })->all();
    }
}
