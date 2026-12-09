<?php

namespace Tests\Feature\Notifications;

use App\Enums\LeagueDivision;
use App\Models\Collectible;
use App\Models\PushAutomation;
use App\Models\PushLog;
use App\Models\User;
use App\Models\UserStreak;
use App\Models\WeeklyLeagueGroup;
use App\Models\WeeklyLeaguePlayer;
use App\Models\WeeklyLeagueSeason;
use App\Services\League\LeagueSeasonService;
use App\Services\Notifications\PushCatalog;
use App\Services\Notifications\ReminderService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesFcm;
use Tests\TestCase;

/**
 * Notifications de la Ligue et de la série : league_season_ending, league_season_result, streak_at_risk
 * (data.type lu par l'app), réglables dans l'admin.
 */
class LeagueAndStreakPushTest extends TestCase
{
    use FakesFcm;

    private WeeklyLeagueSeason $season;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeFcm();
        // Saison du lundi 7 au dimanche 13 décembre 23:59:59 (Abidjan = UTC).
        $this->travelTo(Carbon::parse('2026-12-09 12:00'));
        $this->season = app(LeagueSeasonService::class)->current();
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeFcm();
        parent::tearDown();
    }

    public function test_season_ending_warns_league_players_with_their_rank_six_hours_before_the_end(): void
    {
        $this->group(LeagueDivision::Silver, [['leader', 100], ['second', 50], ['third', 20], [null, 10]]);
        $this->playerWithDevice('not-in-league');

        $this->travelTo(Carbon::parse('2026-12-13 17:30'));
        $this->assertSame(0, app(ReminderService::class)->tick()['league_season_ending']);
        Http::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-12-13 18:00'));
        $this->assertSame(3, app(ReminderService::class)->tick()['league_season_ending']);
        $this->assertSame(['title' => 'Plus que 6 h ! ⏳', 'body' => 'Tu es 3e en Argent, défends ta place.'], $this->messageFor('third')['notification']);
        $this->assertSame('Tu es 1er en Argent, défends ta place.', $this->messageFor('leader')['notification']['body']);
        $this->assertSame(
            ['type' => 'league_season_ending', 'season_id' => (string) $this->season->id, 'rank' => '3', 'division' => 'silver'],
            $this->messageFor('third')['data'],
        );
        $this->assertNull($this->messageFor('not-in-league'));

        // Une seule fois par saison.
        $this->travelTo(Carbon::parse('2026-12-13 18:30'));
        app(ReminderService::class)->tick();
        Http::assertSentCount(3);
    }

    public function test_season_result_reaches_every_ranked_player_once_quiet_hours_are_over(): void
    {
        $this->group(LeagueDivision::Bronze, [['bronze-1', 30], ['bronze-2', 20], [null, 10]]);
        // Groupe de 6 sur 30 places : 1 montée, 1 descente.
        $this->group(LeagueDivision::Silver, [[null, 60], [null, 50], [null, 40], [null, 30], [null, 20], ['silver-6', 10]]);

        // Clôture dimanche à minuit, pendant les heures calmes : rien ne part.
        $this->travelTo(Carbon::parse('2026-12-14 00:01'));
        $this->artisan('league:close-seasons')->assertSuccessful();
        app(ReminderService::class)->tick();
        Http::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-12-14 07:00'));
        $this->assertSame(3, app(ReminderService::class)->tick()['league_season_result']);
        $this->assertSame(
            ['title' => 'Promu en Argent ! 🎉', 'body' => 'Tu finis 1er de ton groupe. Nouvelle saison, nouveaux adversaires !'],
            $this->messageFor('bronze-1')['notification'],
        );
        $this->assertSame(
            ['type' => 'league_season_result', 'season_id' => (string) $this->season->id, 'outcome' => 'promoted', 'rank' => '1', 'division' => 'silver'],
            $this->messageFor('bronze-1')['data'],
        );
        $this->assertSame(['title' => 'Maintenu en Bronze', 'body' => 'Tu finis 2e de ton groupe. Nouvelle saison : vise la montée !'], $this->messageFor('bronze-2')['notification']);
        $this->assertSame('Retour en Bronze', $this->messageFor('silver-6')['notification']['title']);
        $this->assertSame('relegated', $this->messageFor('silver-6')['data']['outcome']);

        // Une annonce, pas une relance : hors plafond, et une seule fois.
        $this->assertSame(0, PushLog::query()->where('is_reminder', true)->count());
        $this->travelTo(Carbon::parse('2026-12-14 07:30'));
        app(ReminderService::class)->tick();
        Http::assertSentCount(3);
    }

    public function test_streak_at_risk_warns_players_with_a_streak_who_have_not_played_today(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 19:00'));
        $this->streak($this->playerWithDevice('at-risk'), 5, today()->subDay());
        $this->streak($this->playerWithDevice('played-today'), 5, today());
        $this->streak($this->playerWithDevice('one-day'), 1, today()->subDay());
        $this->streak(User::factory()->create(), 5, today()->subDay());

        $this->assertSame(1, app(ReminderService::class)->tick()['streak_risk']);
        $message = $this->messageFor('at-risk');
        $this->assertSame('Ta série est en danger 🔥', $message['notification']['title']);
        $this->assertStringContainsString('ta série de 5 jours', mb_strtolower($message['notification']['body']));
        $this->assertSame(['type' => 'streak_at_risk', 'streak' => '5'], $message['data']);
        Http::assertSentCount(1);
    }

    public function test_send_hour_of_streak_at_risk_is_set_in_the_admin(): void
    {
        $this->streak($this->playerWithDevice('at-risk'), 3, today()->subDay());
        PushAutomation::for('streak_risk')->update(['settings' => ['hour' => 20, 'min_streak' => 2]]);

        $this->travelTo(Carbon::parse('2026-12-09 19:00'));
        app(ReminderService::class)->tick();
        Http::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-12-09 20:00'));
        app(ReminderService::class)->tick();
        $this->assertSame(1, $this->messagesFor('at-risk'));
    }

    public function test_a_player_gets_at_most_one_reminder_push_a_day(): void
    {
        [$both] = $this->group(LeagueDivision::Bronze, [['both', 40]]);
        $this->streak($both->user, 4, Carbon::parse('2026-12-12'));
        $this->streak($this->playerWithDevice('streak-only'), 3, Carbon::parse('2026-12-12'));

        // Dimanche 18 h : fin de saison proche ; 19 h : série en danger.
        foreach (['18:00', '19:00', '19:30'] as $time) {
            $this->travelTo(Carbon::parse("2026-12-13 {$time}"));
            app(ReminderService::class)->tick();
        }

        $this->assertSame(1, $this->messagesFor('both'));
        $this->assertSame('league_season_ending', $this->messageFor('both')['data']['type']);
        $this->assertSame(1, $this->messagesFor('streak-only'));
        $this->assertSame('streak_at_risk', $this->messageFor('streak-only')['data']['type']);
    }

    public function test_a_type_disabled_in_the_admin_sends_nothing(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        foreach (PushCatalog::GAME_EVENTS as $key) {
            $this->disableInAdmin($admin, $key);
        }
        $this->group(LeagueDivision::Bronze, [['league', 40], ['league-2', 30]]);
        $this->streak($this->playerWithDevice('streak'), 4, Carbon::parse('2026-12-12'));

        foreach (['2026-12-13 18:00', '2026-12-13 19:00', '2026-12-14 00:01', '2026-12-14 07:00'] as $time) {
            $this->travelTo(Carbon::parse($time));
            $this->artisan('league:close-seasons')->assertSuccessful();
            app(ReminderService::class)->tick();
        }

        $this->assertSame('closed', $this->season->fresh()->status);
        Http::assertNothingSent();
        $this->assertDatabaseCount('push_logs', 0);
    }

    public function test_admin_page_shows_the_three_types_with_their_settings_texts_and_7_day_counts(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $player = User::factory()->create();
        foreach ([1, 2, 8] as $daysAgo) {
            PushLog::query()->create(['user_id' => $player->id, 'type' => 'league_season_result', 'ref' => (string) $daysAgo, 'created_at' => now()->subDays($daysAgo)]);
        }

        $this->get(route('admin.automations.index'))->assertOk()->assertSeeInOrder([
            'Ligue et série',
            'Ligue : fin de saison proche', '6 h avant la fin',
            'Ligue : résultat de la saison', 'À la clôture', '2',
            'Série en danger', 'Chaque jour à 19 h',
            'Relances', 'Rappel du matin',
        ]);

        $this->get(route('admin.automations.edit', 'league_season_ending'))->assertOk()
            ->assertSee('Prévenir avant la fin (heures)')
            ->assertSee('value="6"', false)
            ->assertSee(['{rank}', '{division}', '{hours}'])
            ->assertSee('Tu es {rank} en {division}, défends ta place.');
        $this->get(route('admin.automations.edit', 'league_season_result'))->assertOk()
            ->assertSee(['Montée', 'Maintien', 'Descente', 'Promu en {division} ! 🎉', 'Annonce']);
        $this->get(route('admin.automations.edit', 'streak_risk'))->assertOk()
            ->assertSee(['Heure d’envoi (h)', '{days}', 'Ta série de {days} jours va s’arrêter, joue une partie !']);
    }

    /**
     * Groupe de la saison, joueurs dans l'ordre du classement : [jeton FCM ou null (aucun appareil), points].
     *
     * @return Collection<int, WeeklyLeaguePlayer>
     */
    public function test_season_result_names_the_card_won_at_the_end_of_the_season(): void
    {
        $card = Collectible::query()->create([
            'type' => 'monument', 'name' => 'Pont Henri Konan Bédié', 'slug' => 'pont-henri-konan-bedie', 'rarity' => 'epic', 'is_active' => true,
            'unlock_rule' => Collectible::RULE_LEAGUE_DIVISION, 'unlock_division' => 'silver',
        ]);
        $this->group(LeagueDivision::Bronze, [['bronze-1', 30], ['bronze-2', 20], [null, 10]]);

        $this->travelTo(Carbon::parse('2026-12-14 07:00'));
        $this->artisan('league:close-seasons')->assertSuccessful();
        $this->assertSame(2, app(ReminderService::class)->tick()['league_season_result']);

        // Monté en Argent : la carte de l'Argent, annoncée par la variante « Carte gagnée ».
        $this->assertSame(
            ['title' => 'Nouvelle carte : Pont Henri Konan Bédié ! 🃏', 'body' => 'Tu finis 1er de ton groupe et joues en Argent cette saison. Découvre son histoire dans ta Collection !'],
            $this->messageFor('bronze-1')['notification'],
        );
        $this->assertSame((string) $card->id, $this->messageFor('bronze-1')['data']['card_ids']);
        $this->assertSame('promoted', $this->messageFor('bronze-1')['data']['outcome']);
        $this->assertSame('Maintenu en Bronze', $this->messageFor('bronze-2')['notification']['title']);
        $this->assertArrayNotHasKey('card_ids', $this->messageFor('bronze-2')['data']);
    }

    private function group(LeagueDivision $division, array $players): Collection
    {
        $group = WeeklyLeagueGroup::query()->create(['season_id' => $this->season->id, 'division' => $division, 'size' => 30]);

        return collect($players)->values()->map(fn (array $player, int $index) => WeeklyLeaguePlayer::query()->create([
            'season_id' => $this->season->id,
            'group_id' => $group->id,
            'user_id' => ($player[0] ? $this->playerWithDevice($player[0]) : User::factory()->create())->id,
            'division' => $division,
            'points' => $player[1],
            'points_reached_at' => now()->subMinutes(100 - $index),
        ]));
    }

    private function streak(User $user, int $days, Carbon $lastPlayed): void
    {
        UserStreak::query()->create(['user_id' => $user->id, 'current_streak' => $days, 'longest_streak' => $days, 'last_played_date' => $lastPlayed->toDateString()]);
    }

    private function disableInAdmin(User $admin, string $key): void
    {
        $definition = PushCatalog::get($key);
        $this->actingAs($admin)->put(route('admin.automations.update', $key), [
            'enabled' => '0',
            'settings' => collect($definition['settings'])->map(fn (array $setting) => $setting['default'])->all(),
            'templates' => collect($definition['segments'])
                ->map(fn (array $segment) => ['title' => $segment['title'], 'bodies' => implode("\n", $segment['bodies'])])
                ->all(),
        ])->assertRedirect(route('admin.automations.index'));
        $this->assertFalse(PushAutomation::for($key)->enabled);
    }
}
