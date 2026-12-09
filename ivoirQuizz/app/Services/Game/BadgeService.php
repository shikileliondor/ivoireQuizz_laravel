<?php

namespace App\Services\Game;

use App\Models\User;
use App\Models\UserStreak;
use Illuminate\Support\Facades\DB;

/**
 * Badges du joueur : écran des badges (GET /api/achievements) et badges gagnés en fin de partie.
 *
 * Un badge est acquis dès que sa condition est remplie. Il est alors enregistré dans user_badges et
 * reste acquis même si la condition ne l'est plus (série cassée…). Une fin de partie ne l'annonce
 * qu'une fois : seulement s'il manquait avant cette partie.
 */
class BadgeService
{
    public const BADGES = [
        'first_quiz' => ['name' => 'Premier quiz', 'description' => 'Première partie terminée', 'icon' => 'sports_esports', 'target' => 1],
        'quiz_veteran' => ['name' => 'Quiz passionné', 'description' => '10 parties jouées', 'icon' => 'military_tech', 'target' => 10],
        'perfect_score' => ['name' => 'Sans faute', 'description' => 'Une partie sans aucune erreur', 'icon' => 'workspace_premium', 'target' => 1],
        'streak_3' => ['name' => 'Série de 3 jours', 'description' => '3 jours de jeu d’affilée', 'icon' => 'local_fire_department', 'target' => 3],
        'category_master' => ['name' => 'Expert catégorie', 'description' => '80 % de réussite moyenne dans 3 catégories', 'icon' => 'menu_book', 'target' => 3],
        'challenge_winner' => ['name' => 'Vainqueur', 'description' => 'Un défi entre amis gagné', 'icon' => 'emoji_events', 'target' => 1],
        'collector' => ['name' => 'Collectionneur', 'description' => 'Un album de la Collection complété', 'icon' => 'collections_bookmark', 'target' => 1],
    ];

    public function __construct(private PlayerStatsService $stats) {}

    /**
     * Badges de l'écran des badges, dans l'ordre et le format lus par l'app.
     *
     * @return list<array{id: string, name: string, icon: string, unlocked: bool, progress: int, target: int}>
     */
    public function list(User $user): array
    {
        $progress = $this->progress($user);
        $stored = $this->stored($user);

        return collect(self::BADGES)->map(function (array $badge, string $id) use ($progress, $stored): array {
            $unlocked = $progress[$id] >= $badge['target'] || in_array($id, $stored, true);

            return [
                'id' => $id,
                'name' => $badge['name'],
                'icon' => $badge['icon'],
                'unlocked' => $unlocked,
                'progress' => $unlocked ? $badge['target'] : $progress[$id],
                'target' => $badge['target'],
            ];
        })->values()->all();
    }

    /**
     * Badges déjà acquis (condition remplie ou enregistrés). À relever avant d'enregistrer une partie.
     *
     * @return list<string>
     */
    public function earned(User $user): array
    {
        return array_values(array_unique([...$this->met($user), ...$this->stored($user)]));
    }

    /**
     * Après une partie : enregistre les badges acquis et renvoie ceux que cette partie a débloqués.
     * Deux fins de partie simultanées n'annoncent pas le même badge : seule l'écriture qui l'enregistre le renvoie.
     *
     * @param  list<string>  $before  earned() relevé avant la partie
     * @return list<array{id: string, name: string, description: string}>
     */
    public function unlockNew(User $user, array $before): array
    {
        $stored = $this->stored($user);
        $unlocked = [];

        foreach (array_diff($this->met($user), $stored) as $id) {
            $inserted = DB::table('user_badges')->insertOrIgnore(['user_id' => $user->id, 'badge' => $id, 'created_at' => now()]);
            if ($inserted === 1 && ! in_array($id, $before, true)) {
                $unlocked[] = ['id' => $id, 'name' => self::BADGES[$id]['name'], 'description' => self::BADGES[$id]['description']];
            }
        }

        return $unlocked;
    }

    /**
     * Progression de chaque badge, plafonnée à son objectif. Toutes les parties terminées comptent, quel
     * que soit le mode (partie rapide, quiz du jour, Campagne, Ligue) : PlayerStatsService.
     *
     * @return array<string, int>
     */
    private function progress(User $user): array
    {
        $summary = $this->stats->summary($user);
        $games = $summary['games'];
        $perfect = $summary['perfect'];
        $streak = (int) (UserStreak::query()->where('user_id', $user->id)->value('current_streak') ?? 0);
        $mastered = $this->stats->byCategory($user)->where('success_rate', '>=', 80)->count();
        $challengeWins = DB::table('friend_challenges')->where('status', 'completed')
            ->where(fn ($q) => $q->where('challenger_id', $user->id)->orWhere('opponent_id', $user->id))
            ->where(fn ($q) => $q->whereRaw('(challenger_id = ? AND challenger_score > opponent_score)', [$user->id])
                ->orWhereRaw('(opponent_id = ? AND opponent_score > challenger_score)', [$user->id]))->count();
        // Albums récompensés : la récompense n'est versée qu'à un album complet (CollectionService).
        $albums = DB::table('reward_transactions')->where('user_id', $user->id)->where('source_type', CollectionService::SOURCE_ALBUM)
            ->distinct()->count('source_id');

        $values = [
            'first_quiz' => $games,
            'quiz_veteran' => $games,
            'perfect_score' => (int) $perfect,
            'streak_3' => $streak,
            'category_master' => $mastered,
            'challenge_winner' => $challengeWins,
            'collector' => $albums,
        ];

        return collect(self::BADGES)->map(fn (array $badge, string $id): int => min($values[$id], $badge['target']))->all();
    }

    /** @return list<string> badges dont la condition est remplie maintenant */
    private function met(User $user): array
    {
        return array_keys(array_filter(
            $this->progress($user),
            fn (int $progress, string $id): bool => $progress >= self::BADGES[$id]['target'],
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /** @return list<string> */
    private function stored(User $user): array
    {
        return DB::table('user_badges')->where('user_id', $user->id)->pluck('badge')->all();
    }
}
