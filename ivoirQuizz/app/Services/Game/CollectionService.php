<?php

namespace App\Services\Game;

use App\Enums\GameConstants;
use App\Models\Collectible;
use App\Models\GameplaySetting;
use App\Models\RewardTransaction;
use App\Models\User;
use App\Models\UserCollectible;
use App\Models\WeeklyLeaguePlayer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Collection de cartes, rangées en albums (Collectible::ALBUMS). Les cartes à règle de Ligue (Collectible::RULES)
 * se gagnent en Ligue : bonnes réponses par catégorie (syncLeague) et fin de saison (grantSeasonResult). Les cartes
 * sans règle se gagnent au hasard en Campagne et dans les coffres (unlockRandom). Un album complet rapporte
 * les pièces du réglage collection_album_coins, une seule fois par album.
 */
class CollectionService
{
    public const INTRO = 'Collectionne les grandes figures, les lieux et les traditions qui font la Côte d’Ivoire. Joue en Ligue pour les débloquer.';

    public const SOURCE_LEAGUE_GAME = 'weekly_league_game';

    public const SOURCE_LEAGUE_SEASON = 'weekly_league_season';

    /** Récompense d'album complet : source_id = rang de l'album dans Collectible::ALBUMS (à partir de 1). */
    public const SOURCE_ALBUM = 'collection_album';

    private const RARITY_ORDER = ['common' => 0, 'rare' => 1, 'epic' => 2, 'legendary' => 3];

    public function __construct(private RewardService $rewards) {}

    /** Donne la carte (une seule fois) ; si elle complète son album, verse la récompense d'album. */
    public function unlock(User $user, Collectible $collectible, ?string $sourceType = null, ?int $sourceId = null): UserCollectible
    {
        $owned = UserCollectible::query()->createOrFirst(
            ['user_id' => $user->id, 'collectible_id' => $collectible->id],
            ['source_type' => $sourceType, 'source_id' => $sourceId, 'unlocked_at' => now()]
        );
        if ($owned->wasRecentlyCreated) {
            $this->rewardAlbum($user, (string) $collectible->type);
        }

        return $owned;
    }

    /** Campagne et coffres : une carte sans règle de Ligue, de la ville, sinon de la région, sinon n'importe laquelle. */
    public function unlockRandom(User $user, ?int $regionId = null, ?int $cityId = null, ?string $sourceType = null, ?int $sourceId = null): ?UserCollectible
    {
        $owned = UserCollectible::query()->where('user_id', $user->id)->pluck('collectible_id');
        $base = Collectible::query()->where('is_active', true)->whereNull('unlock_rule')->whereNotIn('id', $owned);
        $collectible = (clone $base)->when($cityId, fn ($q) => $q->where('city_id', $cityId))->inRandomOrder()->first()
            ?? (clone $base)->when($regionId, fn ($q) => $q->where('region_id', $regionId))->inRandomOrder()->first()
            ?? $base->inRandomOrder()->first();

        return $collectible ? $this->unlock($user, $collectible, $sourceType, $sourceId) : null;
    }

    /**
     * Bonnes réponses du joueur en Ligue, par catégorie, toutes saisons confondues.
     *
     * @return array<int, int>
     */
    public function leagueCorrectByCategory(User $user, ?int $categoryId = null): array
    {
        return DB::table('weekly_league_answers as answers')
            ->join('weekly_league_games as games', 'games.id', '=', 'answers.game_id')
            ->join('questions', 'questions.id', '=', 'answers.question_id')
            ->where('games.user_id', $user->id)
            ->where('answers.is_correct', true)
            ->whereNotNull('questions.category_id')
            ->when($categoryId, fn ($query) => $query->where('questions.category_id', $categoryId))
            ->groupBy('questions.category_id')
            ->selectRaw('questions.category_id as category_id, COUNT(*) as total')
            ->pluck('total', 'category_id')
            ->mapWithKeys(fn ($total, $categoryId): array => [(int) $categoryId => (int) $total])
            ->all();
    }

    /**
     * Après une bonne réponse en Ligue : la carte de la catégorie que le joueur vise (pas encore à lui, plus petit
     * objectif pas encore dépassé) et ses bonnes réponses dans la catégorie, cette réponse comprise. completed :
     * l'objectif vient d'être atteint ; la carte est donnée en fin de partie (syncLeague). Null : aucune carte à
     * viser dans la catégorie.
     *
     * @return array{id: int, name: string, rarity: string, image_url: string|null, current: int, target: int, completed: bool}|null
     */
    public function leagueProgress(User $user, ?int $categoryId): ?array
    {
        if (! $categoryId) {
            return null;
        }
        $cards = Collectible::query()->where('is_active', true)->where('unlock_rule', Collectible::RULE_LEAGUE_CATEGORY)
            ->where('unlock_category_id', $categoryId)->where('unlock_target', '>', 0)
            ->whereNotIn('id', UserCollectible::query()->select('collectible_id')->where('user_id', $user->id))
            ->orderBy('unlock_target')->orderBy('id')->get();
        if ($cards->isEmpty()) {
            return null;
        }
        $current = $this->leagueCorrectByCategory($user, $categoryId)[$categoryId] ?? 0;
        $card = $cards->first(fn (Collectible $card): bool => $card->unlock_target >= $current);

        return $card ? $this->progress($card, $current) : null;
    }

    /**
     * Progrès vers une carte de catégorie, tel que l'app l'affiche pendant la partie.
     *
     * @return array{id: int, name: string, rarity: string, image_url: string|null, current: int, target: int, completed: bool}
     */
    public function progress(Collectible $card, int $current): array
    {
        return [
            'id' => $card->id,
            'name' => $card->name,
            'rarity' => $card->rarity,
            'image_url' => $card->imageUrl(),
            'current' => $current,
            'target' => (int) $card->unlock_target,
            'completed' => $current >= (int) $card->unlock_target,
        ];
    }

    /**
     * Débloque les cartes de catégorie dont l'objectif est atteint. Rend les cartes débloquées par cet appel.
     *
     * @return Collection<int, Collectible>
     */
    public function syncLeague(User $user, ?int $gameId = null): Collection
    {
        return $this->syncCategories($user, $this->leagueCorrectByCategory($user), $gameId);
    }

    /**
     * Fin de saison : carte de la division où le joueur monte, et carte du 1er de son groupe dans sa division.
     * Rend les cartes débloquées par cet appel.
     *
     * @return Collection<int, Collectible>
     */
    public function grantSeasonResult(WeeklyLeaguePlayer $player): Collection
    {
        $promoted = $player->outcome === WeeklyLeaguePlayer::PROMOTED && $player->to_division !== $player->division;
        $winner = (int) $player->final_rank === 1;
        if (! $promoted && ! $winner) {
            return collect();
        }

        $owned = UserCollectible::query()->where('user_id', $player->user_id)->pluck('collectible_id');
        $user = User::query()->find($player->user_id);
        if (! $user) {
            return collect();
        }

        return Collectible::query()->where('is_active', true)->whereNotIn('id', $owned)
            ->where(function ($query) use ($player, $promoted, $winner): void {
                if ($promoted) {
                    $query->orWhere(fn ($q) => $q->where('unlock_rule', Collectible::RULE_LEAGUE_DIVISION)->where('unlock_division', $player->to_division->value));
                }
                if ($winner) {
                    $query->orWhere(fn ($q) => $q->where('unlock_rule', Collectible::RULE_LEAGUE_GROUP_WINNER)->where('unlock_division', $player->division->value));
                }
            })
            ->get()
            ->filter(fn (Collectible $card): bool => $this->unlock($user, $card, self::SOURCE_LEAGUE_SEASON, $player->season_id)->wasRecentlyCreated)
            ->values();
    }

    /**
     * Album : toutes les cartes actives (d'un type si demandé), la progression, la prochaine carte à viser et
     * l'avancement de chaque album (toujours les trois, quel que soit le type demandé).
     *
     * @return array{intro: string, unlocked_count: int, total: int, next_card: array|null, albums: list<array>, cards: list<array>}
     */
    public function album(User $user, ?string $type = null): array
    {
        [$all, $owned, $correct] = $this->state($user);
        $cards = $type ? $all->where('type', $type)->values() : $all;
        $list = $cards->map(fn (Collectible $card): array => $this->card($card, $owned->get($card->id), $correct));

        return [
            'intro' => self::INTRO,
            'unlocked_count' => $list->where('unlocked', true)->count(),
            'total' => $list->count(),
            'next_card' => $this->nextCard($cards, $owned, $correct),
            'albums' => $this->albums($all, $owned),
            'cards' => $list->values()->all(),
        ];
    }

    /**
     * Albums que les cartes débloquées viennent de compléter, et les pièces versées pour chacun (0 si l'album
     * avait déjà été récompensé, avant qu'une carte y soit ajoutée).
     *
     * @param  Collection<int, Collectible>  $cards
     * @return list<array{type: string, name: string, reward_coins: int}>
     */
    public function completedAlbums(User $user, Collection $cards): array
    {
        if ($cards->isEmpty()) {
            return [];
        }
        $unlockedAt = UserCollectible::query()->where('user_id', $user->id)->whereIn('collectible_id', $cards->pluck('id'))->min('unlocked_at');

        return $cards->pluck('type')->unique()
            ->filter(fn (string $type): bool => $this->albumId($type) !== null && $this->albumComplete($user, $type))
            ->map(fn (string $type): array => [
                'type' => $type,
                'name' => Collectible::ALBUMS[$type],
                'reward_coins' => (int) $this->albumRewards($user, $type)->where('created_at', '>=', $unlockedAt)->sum('amount'),
            ])
            ->values()->all();
    }

    /**
     * Résumé pour la page Ligue.
     *
     * @return array{unlocked_count: int, total: int, next_card: array|null}
     */
    public function summary(User $user): array
    {
        [$cards, $owned, $correct] = $this->state($user);

        return [
            'unlocked_count' => $cards->filter(fn (Collectible $card): bool => $owned->has($card->id))->count(),
            'total' => $cards->count(),
            'next_card' => $this->nextCard($cards, $owned, $correct),
        ];
    }

    /**
     * Cartes à annoncer (« Nouvelle carte ! »), avec leur histoire.
     *
     * @param  Collection<int, Collectible>  $cards
     * @return list<array>
     */
    public function reveal(User $user, Collection $cards): array
    {
        if ($cards->isEmpty()) {
            return [];
        }
        $owned = UserCollectible::query()->where('user_id', $user->id)->whereIn('collectible_id', $cards->pluck('id'))->get()->keyBy('collectible_id');
        $correct = $this->leagueCorrectByCategory($user);
        $cards->loadMissing('unlockCategory');

        return $cards->map(fn (Collectible $card): array => $this->card($card, $owned->get($card->id), $correct))->values()->all();
    }

    /**
     * Cartes débloquées par une source (fin de saison, partie).
     *
     * @return Collection<int, Collectible>
     */
    public function sourceCards(User $user, string $sourceType, int $sourceId): Collection
    {
        return Collectible::query()->whereIn('id', UserCollectible::query()->select('collectible_id')
            ->where('user_id', $user->id)->where('source_type', $sourceType)->where('source_id', $sourceId))->get();
    }

    /**
     * Carte pour l'app. Verrouillée : nom, rareté, comment l'obtenir et progression ; son histoire reste cachée.
     *
     * @param  array<int, int>  $correct
     */
    public function card(Collectible $card, ?UserCollectible $owned, array $correct): array
    {
        $unlocked = $owned !== null;
        $category = $card->unlock_rule === Collectible::RULE_LEAGUE_CATEGORY && $card->unlock_target > 0;

        return [
            'id' => $card->id,
            'slug' => $card->slug,
            'type' => $card->type,
            'name' => $card->name,
            'rarity' => $card->rarity,
            'image_url' => $card->imageUrl(),
            'unlocked' => $unlocked,
            'unlocked_at' => $owned?->unlocked_at?->utc()->toIso8601ZuluString(),
            'how_to_unlock' => $card->howToUnlock(),
            'progress' => $category
                ? ['current' => $unlocked ? $card->unlock_target : min($correct[$card->unlock_category_id] ?? 0, $card->unlock_target), 'target' => $card->unlock_target]
                : null,
            'description' => $unlocked ? $card->description : null,
            'fun_fact' => $unlocked ? $card->fun_fact : null,
        ];
    }

    /**
     * Cartes actives triées (rareté puis nom), cartes du joueur, bonnes réponses par catégorie ; les cartes de
     * catégorie atteintes sont débloquées au passage.
     *
     * @return array{0: Collection<int, Collectible>, 1: Collection<int, UserCollectible>, 2: array<int, int>}
     */
    private function state(User $user): array
    {
        $correct = $this->leagueCorrectByCategory($user);
        $this->syncCategories($user, $correct);
        $owned = UserCollectible::query()->where('user_id', $user->id)->get()->keyBy('collectible_id');
        $cards = Collectible::query()->with('unlockCategory')->where('is_active', true)
            ->get()
            ->sortBy([
                fn (Collectible $a, Collectible $b): int => (self::RARITY_ORDER[$a->rarity] ?? 0) <=> (self::RARITY_ORDER[$b->rarity] ?? 0),
                fn (Collectible $a, Collectible $b): int => strcmp($a->name, $b->name),
            ])
            ->values();

        return [$cards, $owned, $correct];
    }

    /**
     * Avancement de chaque album, dans l'ordre de Collectible::ALBUMS.
     *
     * @param  Collection<int, Collectible>  $cards  cartes actives
     * @param  Collection<int, UserCollectible>  $owned
     * @return list<array{type: string, name: string, unlocked_count: int, total: int, completed: bool, reward_coins: int}>
     */
    private function albums(Collection $cards, Collection $owned): array
    {
        $reward = $this->albumReward();

        return collect(Collectible::ALBUMS)->map(function (string $name, string $type) use ($cards, $owned, $reward): array {
            $album = $cards->where('type', $type);
            $unlocked = $album->filter(fn (Collectible $card): bool => $owned->has($card->id))->count();

            return [
                'type' => $type,
                'name' => $name,
                'unlocked_count' => $unlocked,
                'total' => $album->count(),
                'completed' => $album->isNotEmpty() && $unlocked === $album->count(),
                'reward_coins' => $reward,
            ];
        })->values()->all();
    }

    private function albumId(string $type): ?int
    {
        $index = array_search($type, array_keys(Collectible::ALBUMS), true);

        return $index === false ? null : $index + 1;
    }

    /** Toutes les cartes actives de l'album sont au joueur. */
    private function albumComplete(User $user, string $type): bool
    {
        $cards = Collectible::query()->where('is_active', true)->where('type', $type);
        $total = (clone $cards)->count();

        return $total > 0 && UserCollectible::query()->where('user_id', $user->id)->whereIn('collectible_id', $cards->select('id'))->count() === $total;
    }

    private function albumRewards(User $user, string $type): Builder
    {
        return RewardTransaction::query()->where('user_id', $user->id)->where('type', GameConstants::REWARD_COIN)
            ->where('source_type', self::SOURCE_ALBUM)->where('source_id', $this->albumId($type));
    }

    private function albumReward(): int
    {
        return max(0, (int) GameplaySetting::valueOf('collection_album_coins'));
    }

    /**
     * Album complet : les pièces du réglage collection_album_coins, une seule fois par album et par joueur. Réglé
     * à 0, la récompense est quand même enregistrée (0 pièce) : elle marque l'album complété (badge collector).
     */
    private function rewardAlbum(User $user, string $type): void
    {
        $albumId = $this->albumId($type);
        if ($albumId === null || ! $this->albumComplete($user, $type)) {
            return;
        }
        $reward = $this->albumReward();
        DB::transaction(function () use ($user, $type, $albumId, $reward): void {
            User::query()->lockForUpdate()->findOrFail($user->id);
            if (! $this->albumRewards($user, $type)->exists()) {
                $this->rewards->addCoins($user, $reward, self::SOURCE_ALBUM, $albumId, 'Album complet : '.Collectible::ALBUMS[$type]);
            }
        });
    }

    /**
     * @param  array<int, int>  $correct
     * @return Collection<int, Collectible>
     */
    private function syncCategories(User $user, array $correct, ?int $gameId = null): Collection
    {
        $owned = UserCollectible::query()->where('user_id', $user->id)->pluck('collectible_id');

        return Collectible::query()->where('is_active', true)->where('unlock_rule', Collectible::RULE_LEAGUE_CATEGORY)
            ->whereNotIn('id', $owned)->where('unlock_target', '>', 0)->get()
            ->filter(fn (Collectible $card): bool => ($correct[$card->unlock_category_id] ?? 0) >= $card->unlock_target)
            ->filter(fn (Collectible $card): bool => $this->unlock($user, $card, $gameId ? self::SOURCE_LEAGUE_GAME : null, $gameId)->wasRecentlyCreated)
            ->values();
    }

    /**
     * Prochaine carte de Ligue à viser : la carte de catégorie la plus avancée, sinon la carte de division la plus
     * basse, sinon celle du 1er de groupe.
     *
     * @param  Collection<int, Collectible>  $cards
     * @param  Collection<int, UserCollectible>  $owned
     * @param  array<int, int>  $correct
     */
    private function nextCard(Collection $cards, Collection $owned, array $correct): ?array
    {
        $open = $cards->reject(fn (Collectible $card): bool => $owned->has($card->id) || $card->unlock_rule === null);
        $next = $open->where('unlock_rule', Collectible::RULE_LEAGUE_CATEGORY)->filter(fn (Collectible $card): bool => $card->unlock_target > 0)
            ->sortBy([
                fn (Collectible $a, Collectible $b): int => ($correct[$b->unlock_category_id] ?? 0) / $b->unlock_target <=> ($correct[$a->unlock_category_id] ?? 0) / $a->unlock_target,
                fn (Collectible $a, Collectible $b): int => $a->unlock_target <=> $b->unlock_target,
            ])->first()
            ?? $open->where('unlock_rule', Collectible::RULE_LEAGUE_DIVISION)->sortBy(fn (Collectible $card): int => $card->unlock_division?->level() ?? 99)->first()
            ?? $open->firstWhere('unlock_rule', Collectible::RULE_LEAGUE_GROUP_WINNER);

        return $next ? $this->card($next, null, $correct) : null;
    }
}
