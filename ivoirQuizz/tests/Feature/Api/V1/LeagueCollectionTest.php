<?php

namespace Tests\Feature\Api\V1;

use App\Enums\LeagueDivision;
use App\Models\Answer;
use App\Models\Category;
use App\Models\Collectible;
use App\Models\GameplaySetting;
use App\Models\Question;
use App\Models\RewardTransaction;
use App\Models\User;
use App\Models\UserCollectible;
use App\Models\WeeklyLeagueGroup;
use App\Models\WeeklyLeaguePlayer;
use App\Services\Game\CollectionService;
use App\Services\League\LeagueSeasonService;
use App\Support\CollectionCards;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Collection gagnée en Ligue : cartes de catégorie, de division et de 1er de groupe, album et admin. */
class LeagueCollectionTest extends TestCase
{
    use RefreshDatabase;

    private Category $sport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00:00'));
        GameplaySetting::query()->create(['key' => 'league_enabled', 'value' => '1']);
        $this->sport = Category::query()->create(['name' => 'Sport', 'slug' => 'sport', 'is_active' => true]);
        $music = Category::query()->create(['name' => 'Musique', 'slug' => 'musique', 'is_active' => true]);
        for ($i = 1; $i <= 12; $i++) {
            $question = Question::query()->create(['category_id' => $this->sport->id, 'question_text' => "Sport {$i}", 'points' => 10, 'is_active' => true]);
            foreach ([true, false] as $index => $correct) {
                $question->answers()->create(['answer_text' => "Option {$index}", 'is_correct' => $correct, 'order' => $index + 1]);
            }
        }

        $this->card('Cheick Cissé', 'personality', 'rare', ['unlock_rule' => Collectible::RULE_LEAGUE_CATEGORY, 'unlock_category_id' => $this->sport->id, 'unlock_target' => 3]);
        $this->card('Didier Drogba', 'personality', 'epic', ['unlock_rule' => Collectible::RULE_LEAGUE_CATEGORY, 'unlock_category_id' => $this->sport->id, 'unlock_target' => 6]);
        $this->card('Alpha Blondy', 'personality', 'rare', ['unlock_rule' => Collectible::RULE_LEAGUE_CATEGORY, 'unlock_category_id' => $music->id, 'unlock_target' => 3]);
        $this->card('Pont Henri Konan Bédié', 'monument', 'epic', ['unlock_rule' => Collectible::RULE_LEAGUE_DIVISION, 'unlock_division' => 'silver']);
        $this->card('Félix Houphouët-Boigny', 'personality', 'legendary', ['unlock_rule' => Collectible::RULE_LEAGUE_GROUP_WINNER, 'unlock_division' => 'diamond']);
    }

    public function test_right_answers_in_a_category_unlock_its_card_at_the_end_of_the_game(): void
    {
        $me = User::factory()->create();
        Sanctum::actingAs($me);

        $album = $this->getJson('/api/v1/collection')->assertOk()->json('data');
        $this->assertSame([0, 5], [$album['unlocked_count'], $album['total']]);
        $this->assertStringStartsWith('Collectionne les grandes figures', $album['intro']);
        // Rares d'abord, puis épiques et légendaires, chacune par nom.
        $this->assertSame(['Alpha Blondy', 'Cheick Cissé', 'Didier Drogba', 'Pont Henri Konan Bédié', 'Félix Houphouët-Boigny'], array_column($album['cards'], 'name'));
        $cheick = collect($album['cards'])->firstWhere('name', 'Cheick Cissé');
        $this->assertSame(['id', 'slug', 'type', 'name', 'rarity', 'image_url', 'unlocked', 'unlocked_at', 'how_to_unlock', 'progress', 'description', 'fun_fact'], array_keys($cheick));
        // Verrouillée : comment l'obtenir et la progression, mais pas son histoire.
        $this->assertSame([false, 'Réponds juste à 3 questions Sport en Ligue.', ['current' => 0, 'target' => 3], null, null], [$cheick['unlocked'], $cheick['how_to_unlock'], $cheick['progress'], $cheick['description'], $cheick['fun_fact']]);
        $this->assertSame('Monte en Argent en Ligue.', collect($album['cards'])->firstWhere('name', 'Pont Henri Konan Bédié')['how_to_unlock']);
        $this->assertSame('Finis 1er de ton groupe en Diamant en Ligue.', collect($album['cards'])->firstWhere('name', 'Félix Houphouët-Boigny')['how_to_unlock']);

        // 4 bonnes réponses en Sport : la carte de Cheick Cissé (3) est gagnée, Drogba avance (4/6).
        $game = $this->postJson('/api/v1/league/games')->assertCreated()->json('data');
        foreach (array_slice(array_column($game['questions'], 'id'), 0, 4) as $id) {
            $this->travel(1)->seconds();
            $this->postJson("/api/v1/league/games/{$game['game_id']}/answers", ['question_id' => $id, 'option_id' => $this->right($id), 'time_ms' => 1000])->assertOk();
        }
        $finish = $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk()->json();
        $cards = $finish['data']['unlocked_cards'];
        $this->assertSame(['Cheick Cissé'], array_column($cards, 'name'));
        $this->assertTrue($cards[0]['unlocked']);
        $this->assertSame('Il a gagné la finale.', $cards[0]['fun_fact']);
        $this->assertSame('Champion olympique.', $cards[0]['description']);
        $this->assertSame($finish, $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk()->json(), 'Annoncée une seule fois, même réponse au second appel.');

        $album = $this->getJson('/api/v1/collection')->assertOk()->json('data');
        $this->assertSame(1, $album['unlocked_count']);
        $this->assertSame(['current' => 4, 'target' => 6], collect($album['cards'])->firstWhere('name', 'Didier Drogba')['progress']);
        // Prochaine carte : la plus avancée.
        $this->assertSame('Didier Drogba', $album['next_card']['name']);
        $this->getJson('/api/v1/league')->assertOk()
            ->assertJsonPath('data.collection.unlocked_count', 1)
            ->assertJsonPath('data.collection.total', 5)
            ->assertJsonPath('data.collection.next_card.name', 'Didier Drogba');
        $this->getJson('/api/v1/collection/monuments')->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_each_right_answer_shows_the_progress_toward_the_card_of_its_category(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $game = $this->postJson('/api/v1/league/games')->assertCreated()->json('data');
        // Carte à viser pendant le compte à rebours, verrouillée.
        $this->assertSame(['id', 'slug', 'type', 'name', 'rarity', 'image_url', 'unlocked', 'unlocked_at', 'how_to_unlock', 'progress', 'description', 'fun_fact'], array_keys($game['next_card']));
        $this->assertFalse($game['next_card']['unlocked']);

        $ids = array_column($game['questions'], 'id');
        $answer = function (int $id, bool $right) use ($game): ?array {
            $this->travel(1)->seconds();
            $option = $right ? $this->right($id) : (int) Answer::query()->where('question_id', $id)->where('is_correct', false)->value('id');

            return $this->postJson("/api/v1/league/games/{$game['game_id']}/answers", ['question_id' => $id, 'option_id' => $option, 'time_ms' => 1000])->assertOk()->json('data.card');
        };
        $cheick = Collectible::query()->where('slug', 'cheick-cisse')->value('id');
        $this->assertSame(['id' => $cheick, 'name' => 'Cheick Cissé', 'rarity' => 'rare', 'image_url' => null, 'current' => 1, 'target' => 3, 'completed' => false], $answer($ids[0], true));
        $this->assertNull($answer($ids[1], false), 'Une mauvaise réponse ne fait rien avancer.');
        $this->assertSame([2, false], array_values(array_intersect_key($answer($ids[2], true), ['current' => 0, 'completed' => 0])));
        // Objectif atteint : « carte gagnée » pendant la partie, donnée en fin de partie.
        $this->assertSame(['Cheick Cissé', 3, 3, true], array_values(array_intersect_key($answer($ids[3], true), ['name' => 0, 'current' => 0, 'target' => 0, 'completed' => 0])));
        $this->assertSame(['Didier Drogba', 4, 6, false], array_values(array_intersect_key($answer($ids[4], true), ['name' => 0, 'current' => 0, 'target' => 0, 'completed' => 0])));

        $finish = $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk()->json('data');
        $this->assertSame(['Cheick Cissé'], array_column($finish['unlocked_cards'], 'name'));
        // Récapitulatif : la carte que chaque bonne réponse a fait avancer, au compte de ce moment-là.
        $recap = collect($finish['recap'])->keyBy('question_id');
        $this->assertSame([1, 3, false, true], [$recap[$ids[0]]['card']['current'], $recap[$ids[0]]['card']['target'], $recap[$ids[0]]['card']['completed'], $recap[$ids[3]]['card']['completed']]);
        $this->assertNull($recap[$ids[1]]['card']);
        $this->assertSame('Didier Drogba', $recap[$ids[4]]['card']['name']);
        $this->assertNull($recap[$ids[5]]['card'], 'Question sans réponse.');
    }

    public function test_completing_an_album_pays_its_reward_once_and_gives_the_collector_badge(): void
    {
        Sanctum::actingAs($me = User::factory()->create());
        $this->card('Garba', 'tradition', 'rare', ['unlock_rule' => Collectible::RULE_LEAGUE_CATEGORY, 'unlock_category_id' => $this->sport->id, 'unlock_target' => 2]);

        $albums = $this->getJson('/api/v1/collection')->assertOk()->json('data.albums');
        $this->assertSame(['personality', 'monument', 'tradition'], array_column($albums, 'type'));
        $this->assertSame(['type' => 'tradition', 'name' => 'Traditions et saveurs', 'unlocked_count' => 0, 'total' => 1, 'completed' => false, 'reward_coins' => 200], $albums[2]);
        $this->getJson('/api/v1/collection/traditions')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.cards.0.name', 'Garba')
            ->assertJsonPath('data.albums.0.total', 4);

        $finish = $this->playRightAnswers(2);
        $this->assertSame(['Garba'], array_column($finish['unlocked_cards'], 'name'));
        $this->assertSame([['type' => 'tradition', 'name' => 'Traditions et saveurs', 'reward_coins' => 200]], $finish['completed_albums']);
        $this->assertContains('collector', array_column($finish['unlocked_badges'], 'id'));
        $this->assertDatabaseHas('reward_transactions', ['user_id' => $me->id, 'source_type' => CollectionService::SOURCE_ALBUM, 'source_id' => 3, 'amount' => 200]);
        $this->getJson('/api/v1/collection')->assertOk()->assertJsonPath('data.albums.2.completed', true);

        // Carte ajoutée ensuite à l'album complet : le compléter à nouveau est annoncé, mais pas payé une seconde fois.
        $this->card('Alloco', 'tradition', 'common', ['unlock_rule' => Collectible::RULE_LEAGUE_CATEGORY, 'unlock_category_id' => $this->sport->id, 'unlock_target' => 4]);
        $this->travel(1)->minutes();
        $finish = $this->playRightAnswers(2);
        $this->assertContains('Alloco', array_column($finish['unlocked_cards'], 'name'));
        $this->assertSame([['type' => 'tradition', 'name' => 'Traditions et saveurs', 'reward_coins' => 0]], $finish['completed_albums']);
        $this->assertSame(1, RewardTransaction::query()->where('user_id', $me->id)->where('source_type', CollectionService::SOURCE_ALBUM)->count());
    }

    public function test_the_card_files_create_the_thirty_cards_of_the_three_albums(): void
    {
        Collectible::query()->forceDelete();
        foreach (['histoire', 'geographie', 'gastronomie', 'culture', 'monuments', 'patrimoine'] as $slug) {
            Category::query()->create(['name' => ucfirst($slug), 'slug' => $slug, 'is_active' => true]);
        }

        CollectionCards::apply();
        CollectionCards::apply();

        $this->assertSame(['monument' => 10, 'personality' => 10, 'tradition' => 10], Collectible::query()->toBase()->groupBy('type')->orderBy('type')->selectRaw('type, COUNT(*) as total')->pluck('total', 'type')->map(fn ($total) => (int) $total)->all());
        // Chaque carte a son histoire et une règle de Ligue.
        $this->assertSame(0, Collectible::query()->where(fn ($q) => $q->whereNull('unlock_rule')->orWhereNull('description')->orWhereNull('fun_fact'))->count());
        $attieke = Collectible::query()->where('slug', 'attieke')->first();
        $this->assertSame(['tradition', 'Attiéké', Collectible::RULE_LEAGUE_CATEGORY, 5, 'gastronomie'], [$attieke->type, $attieke->name, $attieke->unlock_rule, $attieke->unlock_target, $attieke->unlockCategory->slug]);

        // Une carte supprimée dans l'admin n'est pas recréée.
        Collectible::query()->where('slug', 'garba')->first()->delete();
        CollectionCards::apply();
        $this->assertSame(29, Collectible::query()->count());
    }

    public function test_season_end_gives_the_division_card_to_promoted_players_and_the_winner_card(): void
    {
        $season = app(LeagueSeasonService::class)->current();
        $bronze = $this->group($season->id, LeagueDivision::Bronze, [30, 20, 10]);
        $diamond = $this->group($season->id, LeagueDivision::Diamond, [50, 40]);

        app(LeagueSeasonService::class)->closeNow();

        $owned = fn (WeeklyLeaguePlayer $player) => UserCollectible::query()->where('user_id', $player->user_id)->with('collectible')->get()->pluck('collectible.name')->all();
        $this->assertSame(['Pont Henri Konan Bédié'], $owned($bronze[0]), 'Monté en Argent.');
        $this->assertSame([], $owned($bronze[1]));
        $this->assertSame(['Félix Houphouët-Boigny'], $owned($diamond[0]), '1er du groupe Diamant.');
        $this->assertSame([], $owned($diamond[1]));

        Sanctum::actingAs($bronze[0]->user);
        $cards = $this->getJson('/api/v1/league')->assertOk()->json('data.last_season_result.unlocked_cards');
        $this->assertSame(['Pont Henri Konan Bédié'], array_column($cards, 'name'));
        $this->assertSame('Un pont sur la lagune.', $cards[0]['description']);
    }

    public function test_campaign_and_chests_only_give_cards_without_a_league_rule(): void
    {
        $user = User::factory()->create();
        $this->card('Mosquée de Kong', 'monument', 'rare', []);
        $collection = app(CollectionService::class);

        $this->assertSame('Mosquée de Kong', $collection->unlockRandom($user)?->collectible->name);
        $this->assertNull($collection->unlockRandom($user), 'Les autres cartes se gagnent en Ligue.');
    }

    public function test_card_texts_and_rules_fill_only_empty_fields(): void
    {
        Collectible::query()->forceDelete();
        $this->card('Alpha Blondy', 'personality', 'rare', ['description' => 'Texte de l’admin.']);
        $this->card('Bernard Dadié', 'personality', 'rare', ['description' => null, 'fun_fact' => null]);

        CollectionCards::apply();

        $alpha = Collectible::query()->where('slug', 'alpha-blondy')->first();
        $this->assertSame('Texte de l’admin.', $alpha->description, 'Un texte de l’admin est gardé.');
        $this->assertStringStartsWith('Son premier album', $alpha->fun_fact);
        $this->assertSame([Collectible::RULE_LEAGUE_CATEGORY, 10], [$alpha->unlock_rule, $alpha->unlock_target]);
        $this->assertSame(Category::query()->where('slug', 'musique')->value('id'), $alpha->unlock_category_id);
        // Catégorie « culture » absente : la carte reste sans règle, à régler dans l'admin.
        $dadie = Collectible::query()->where('slug', 'bernard-dadie')->first();
        $this->assertNull($dadie->unlock_rule);
        $this->assertStringStartsWith('Écrivain, poète', $dadie->description);
    }

    public function test_admin_sets_the_story_and_the_unlock_rule_of_a_card(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['is_admin' => true]);
        $card = Collectible::query()->where('slug', 'alpha-blondy')->firstOrFail();
        $form = ['type' => 'personality', 'name' => 'Alpha Blondy', 'rarity' => 'rare', 'description' => 'Reggae.', 'fun_fact' => 'Jah Glory.', 'is_active' => '1'];

        $this->actingAs($admin)->put(route('admin.collectibles.update', $card), $form + ['unlock_rule' => Collectible::RULE_LEAGUE_CATEGORY])
            ->assertSessionHasErrors(['unlock_category_id', 'unlock_target']);
        $this->actingAs($admin)->put(route('admin.collectibles.update', $card), $form + [
            'unlock_rule' => Collectible::RULE_LEAGUE_DIVISION, 'unlock_division' => 'gold', 'unlock_category_id' => $this->sport->id, 'unlock_target' => 5,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $card->refresh();
        $this->assertSame(['Jah Glory.', Collectible::RULE_LEAGUE_DIVISION, LeagueDivision::Gold, null, null], [$card->fun_fact, $card->unlock_rule, $card->unlock_division, $card->unlock_category_id, $card->unlock_target]);
        $this->actingAs($admin)->get(route('admin.collectibles.index'))->assertOk()->assertSee('Monte en Or en Ligue.');
        $this->actingAs($admin)->get(route('admin.collectibles.edit', $card))->assertOk()->assertSee('Le savais-tu ?')->assertSee('Comment l’obtenir');
    }

    private function card(string $name, string $type, string $rarity, array $attributes): Collectible
    {
        $stories = [
            'Cheick Cissé' => ['Champion olympique.', 'Il a gagné la finale.'],
            'Pont Henri Konan Bédié' => ['Un pont sur la lagune.', 'Le troisième pont.'],
        ];

        return Collectible::query()->create($attributes + [
            'type' => $type, 'name' => $name, 'slug' => str($name)->slug()->value(), 'rarity' => $rarity, 'is_active' => true,
            'description' => $stories[$name][0] ?? null, 'fun_fact' => $stories[$name][1] ?? null,
        ]);
    }

    /** Partie de Ligue : $count bonnes réponses, puis fin de partie. */
    private function playRightAnswers(int $count): array
    {
        $game = $this->postJson('/api/v1/league/games')->assertCreated()->json('data');
        foreach (array_slice(array_column($game['questions'], 'id'), 0, $count) as $id) {
            $this->travel(1)->seconds();
            $this->postJson("/api/v1/league/games/{$game['game_id']}/answers", ['question_id' => $id, 'option_id' => $this->right($id), 'time_ms' => 1000])->assertOk();
        }

        return $this->postJson("/api/v1/league/games/{$game['game_id']}/finish")->assertOk()->json('data');
    }

    private function right(int $questionId): int
    {
        return (int) Answer::query()->where('question_id', $questionId)->where('is_correct', true)->value('id');
    }

    /** @return list<WeeklyLeaguePlayer> */
    private function group(int $seasonId, LeagueDivision $division, array $points): array
    {
        $group = WeeklyLeagueGroup::query()->create(['season_id' => $seasonId, 'division' => $division, 'size' => 30]);

        return collect($points)->values()->map(fn (int $total, int $index) => WeeklyLeaguePlayer::query()->create([
            'season_id' => $seasonId, 'group_id' => $group->id, 'user_id' => User::factory()->create()->id,
            'division' => $division, 'points' => $total, 'points_reached_at' => now()->subMinutes(100 - $index),
        ]))->all();
    }
}
