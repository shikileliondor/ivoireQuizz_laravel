<?php

namespace App\Services\League;

use App\Enums\LeagueDivision;
use App\Models\GameplaySetting;
use App\Models\User;
use App\Models\WeeklyLeagueGame;
use App\Models\WeeklyLeagueGroup;
use App\Models\WeeklyLeaguePlayer;
use App\Models\WeeklyLeagueSeason;
use App\Services\Game\CollectionService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Saisons du mode Ligue : ouverture, placement des joueurs en groupes, points, classement et clôture.
 *
 * Verrous toujours pris dans le même ordre (saison, partie, joueur) : la clôture prend la saison en
 * écriture, une fin de partie en lecture partagée. Aucun point n'arrive donc pendant le calcul des résultats.
 */
class LeagueSeasonService
{
    public function __construct(private CollectionService $collection) {}

    public const TIMEZONE = 'Africa/Abidjan';

    /** Saison en cours. Clôt d'abord une semaine finie si la tâche planifiée n'est pas encore passée. */
    public function current(): WeeklyLeagueSeason
    {
        $now = now();
        $season = WeeklyLeagueSeason::query()->where('status', WeeklyLeagueSeason::ACTIVE)
            ->where('starts_at', '<=', $now)->where('ends_at', '>=', $now)->latest('id')->first();
        if ($season) {
            return $season;
        }

        $this->closeEnded();

        return $this->open($now);
    }

    /** Tâche planifiée : clôt chaque saison dont la semaine est finie. Renvoie le nombre de saisons closes. */
    public function closeEnded(): int
    {
        return WeeklyLeagueSeason::query()->where('status', WeeklyLeagueSeason::ACTIVE)->where('ends_at', '<', now())
            ->pluck('id')->filter(fn (int $id): bool => $this->close($id, 'schedule'))->count();
    }

    /**
     * Bouton admin : clôt tout de suite la saison en cours, comme la tâche planifiée. Si la semaine
     * n'est pas finie, une nouvelle saison prend le relais jusqu'à dimanche soir.
     */
    public function closeNow(): int
    {
        $closed = WeeklyLeagueSeason::query()->where('status', WeeklyLeagueSeason::ACTIVE)
            ->pluck('id')->filter(fn (int $id): bool => $this->close($id, 'admin'))->count();
        if ($closed > 0) {
            $this->open(now());
        }

        return $closed;
    }

    /** Clôture : parties ouvertes comptées, puis montées et descentes groupe par groupe. */
    public function close(int $seasonId, string $by): bool
    {
        return DB::transaction(function () use ($seasonId, $by): bool {
            $season = WeeklyLeagueSeason::query()->whereKey($seasonId)->lockForUpdate()->first();
            if (! $season?->isActive()) {
                return false;
            }

            // Une partie commencée avant la fin compte avec les réponses déjà données.
            WeeklyLeagueGame::query()->where('season_id', $season->id)->where('status', WeeklyLeagueGame::STARTED)
                ->get()->each(fn (WeeklyLeagueGame $game) => $this->settle($game));

            $settings = GameplaySetting::section('league');
            $season->groups()->each(function (WeeklyLeagueGroup $group) use ($settings): void {
                $players = $group->ranking()->get()->values();
                [$up, $down] = $this->movements($group, $players->count(), $settings);
                foreach ($players as $index => $player) {
                    $rank = $index + 1;
                    $outcome = match (true) {
                        $rank <= $up => WeeklyLeaguePlayer::PROMOTED,
                        $rank > $players->count() - $down => WeeklyLeaguePlayer::RELEGATED,
                        default => WeeklyLeaguePlayer::STAYED,
                    };
                    $player->update([
                        'final_rank' => $rank,
                        'outcome' => $outcome,
                        'to_division' => match ($outcome) {
                            WeeklyLeaguePlayer::PROMOTED => $group->division->above(),
                            WeeklyLeaguePlayer::RELEGATED => $group->division->below(),
                            default => $group->division,
                        },
                    ]);
                    // Cartes de la Collection : division atteinte, 1er du groupe.
                    $this->collection->grantSeasonResult($player);
                }
            });

            $season->update(['status' => WeeklyLeagueSeason::CLOSED, 'closed_at' => now(), 'closed_by' => $by]);

            return true;
        });
    }

    /**
     * Montées et descentes de ce groupe. Groupe incomplet : nombres réduits en proportion (arrondis à
     * l'inférieur), au moins 1 montée dès 2 joueurs. Personne ne monte au-dessus de la division la plus
     * haute ni ne descend sous la plus basse.
     *
     * @return array{0: int, 1: int}
     */
    public function movements(WeeklyLeagueGroup $group, int $players, ?array $settings = null): array
    {
        $settings ??= GameplaySetting::section('league');
        $up = (int) $settings['league_promotion_count'];
        $down = (int) $settings['league_relegation_count'];

        if ($players < $group->size) {
            $minimumUp = $up > 0 && $players >= 2 ? 1 : 0;
            $up = max($minimumUp, intdiv($up * $players, max(1, $group->size)));
            $down = intdiv($down * $players, max(1, $group->size));
        }
        if ($group->division->isHighest()) {
            $up = 0;
        }
        if ($group->division->isLowest()) {
            $down = 0;
        }
        $up = min($up, $players);

        return [$up, min($down, $players - $up)];
    }

    /** Division du joueur : celle de sa dernière saison jouée (après montée ou descente), Bronze au départ. */
    public function divisionOf(User $user): LeagueDivision
    {
        return WeeklyLeaguePlayer::query()->where('user_id', $user->id)->whereNotNull('to_division')
            ->orderByDesc('season_id')->first()?->to_division ?? LeagueDivision::Bronze;
    }

    /**
     * Place le joueur dans le dernier groupe ouvert de sa division, ou en ouvre un nouveau s'il est plein.
     * À appeler dans une transaction qui tient la saison en lecture partagée.
     */
    public function join(User $user, WeeklyLeagueSeason $season, array $settings): WeeklyLeaguePlayer
    {
        $existing = WeeklyLeaguePlayer::query()->where('season_id', $season->id)->where('user_id', $user->id)->first();
        if ($existing) {
            return $existing;
        }

        $division = $this->divisionOf($user);
        $group = WeeklyLeagueGroup::query()->where('season_id', $season->id)->where('division', $division)
            ->latest('id')->lockForUpdate()->first();
        // Lecture verrouillée : compte les arrivées validées entre-temps, jamais plus de joueurs que de places.
        if (! $group || WeeklyLeaguePlayer::query()->where('group_id', $group->id)->sharedLock()->count() >= $group->size) {
            $group = WeeklyLeagueGroup::query()->create(['season_id' => $season->id, 'division' => $division, 'size' => (int) $settings['league_group_size']]);
        }

        try {
            return WeeklyLeaguePlayer::query()->create([
                'season_id' => $season->id,
                'group_id' => $group->id,
                'user_id' => $user->id,
                'division' => $division,
                'points' => 0,
                'points_reached_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Double appel simultané : lecture verrouillée pour voir la place que l'autre requête vient d'enregistrer.
            return WeeklyLeaguePlayer::query()->where('season_id', $season->id)->where('user_id', $user->id)->sharedLock()->first() ?? throw $e;
        }
    }

    /**
     * Termine une partie et verse ses points au classement de la saison, une seule fois. Si la saison est
     * déjà close, la partie est terminée sans rien changer au classement.
     */
    public function settle(WeeklyLeagueGame $game): WeeklyLeagueGame
    {
        return DB::transaction(function () use ($game): WeeklyLeagueGame {
            $season = WeeklyLeagueSeason::query()->whereKey($game->season_id)->sharedLock()->firstOrFail();
            $game = WeeklyLeagueGame::query()->whereKey($game->id)->lockForUpdate()->firstOrFail();
            if ($game->isFinished()) {
                return $game;
            }
            $player = WeeklyLeaguePlayer::query()->whereKey($game->player_id)->lockForUpdate()->firstOrFail();

            $answers = $game->answers()->get();
            $credited = $season->isActive();
            $timeBonus = $credited ? $this->timeBonus($game, $answers) : 0;
            $points = $credited ? (int) $answers->sum('points') + $timeBonus : 0;
            $rankBefore = $credited ? $player->currentRank() : ($player->final_rank ?? $player->currentRank());
            if ($points > 0) {
                $player->update(['points' => $player->points + $points, 'points_reached_at' => now()]);
            }

            $game->update([
                'status' => WeeklyLeagueGame::FINISHED,
                // Une question sans réponse compte comme fausse.
                'correct_answers' => $answers->where('is_correct', true)->count(),
                'league_points' => $points,
                'time_bonus_points' => $timeBonus,
                'total_points' => $player->points,
                'rank_before' => $rankBefore,
                'rank_after' => $credited ? $player->currentRank() : $rankBefore,
                'group_size' => WeeklyLeaguePlayer::query()->where('group_id', $player->group_id)->count(),
                'finished_at' => now(),
            ]);
            // Partie jouée (au moins une réponse) : comptée avec les autres modes (PlayerStatsService::finishedLeagueGames).
            if ($answers->whereNotNull('answered_at')->isNotEmpty()) {
                User::query()->whereKey($game->user_id)->increment('games_played');
            }

            return $game;
        });
    }

    /**
     * Chrono partagé : les secondes restantes rapportent des points, seulement si le joueur a répondu à toutes
     * les questions avant la fin du chrono (une partie abandonnée ou au chrono épuisé n'a pas de bonus).
     */
    private function timeBonus(WeeklyLeagueGame $game, Collection $answers): int
    {
        if (! $game->usesSharedTimer() || (int) $game->remaining_ms <= 0 || $answers->contains(fn ($answer): bool => $answer->answered_at === null)) {
            return 0;
        }

        return intdiv((int) $game->remaining_ms, 1000) * (int) $game->points_per_second;
    }

    /** Données de GET /api/v1/league. */
    public function standing(User $user): array
    {
        $season = $this->current();
        $player = WeeklyLeaguePlayer::query()->where('season_id', $season->id)->where('user_id', $user->id)->with('group')->first();
        $group = null;
        $me = null;

        if ($player) {
            $players = $player->group->ranking()->with('user:id,name,pseudo')->get()->values()
                ->map(fn (WeeklyLeaguePlayer $row, int $index): array => [
                    'user_id' => $row->user_id,
                    'pseudo' => $row->user?->publicName(),
                    'points' => $row->points,
                    'rank' => $index + 1,
                    'is_me' => $row->user_id === $user->id,
                ]);
            [$up, $down] = $this->movements($player->group, $players->count());
            $group = [
                'id' => $player->group->id,
                'size' => $player->group->size,
                'promotion_count' => $up,
                'relegation_count' => $down,
                'players' => $players->all(),
            ];
            $me = ['points' => $player->points, 'rank' => $players->firstWhere('is_me')['rank']];
        }

        $last = WeeklyLeaguePlayer::query()->where('user_id', $user->id)->whereNotNull('outcome')->orderByDesc('season_id')->first();
        $seasonCards = $last ? $this->collection->sourceCards($user, CollectionService::SOURCE_LEAGUE_SEASON, (int) $last->season_id) : collect();

        return [
            'division' => ($player?->division ?? $this->divisionOf($user))->toArray(),
            'season' => ['id' => $season->id, 'ends_at' => $season->ends_at->utc()->toIso8601ZuluString()],
            'group' => $group,
            'me' => $me,
            'last_season_result' => $last ? [
                'season_id' => $last->season_id,
                'outcome' => $last->outcome,
                'from_division' => $last->division->toArray(),
                'to_division' => $last->to_division->toArray(),
                'rank' => $last->final_rank,
                // Cartes gagnées à cette fin de saison (montée, 1er du groupe), avec leur histoire, et albums complétés.
                'unlocked_cards' => $this->collection->reveal($user, $seasonCards),
                'completed_albums' => $this->collection->completedAlbums($user, $seasonCards),
            ] : null,
            // Collection : cartes gagnées et prochaine carte à viser.
            'collection' => $this->collection->summary($user),
        ];
    }

    /** Ouvre la saison de la semaine de $now ; après une clôture anticipée, une suivante (#2, #3…). */
    private function open(CarbonInterface $now): WeeklyLeagueSeason
    {
        $local = CarbonImmutable::instance($now)->setTimezone(self::TIMEZONE);
        $start = $local->startOfWeek(CarbonInterface::MONDAY);
        $end = $local->endOfWeek(CarbonInterface::SUNDAY)->startOfSecond();
        $week = $start->toDateString();
        $previous = WeeklyLeagueSeason::query()->where('key', $week)->orWhere('key', 'like', $week.'#%')->count();

        return WeeklyLeagueSeason::query()->createOrFirst(
            ['key' => $previous === 0 ? $week : $week.'#'.($previous + 1)],
            [
                'starts_at' => ($previous === 0 ? $start : CarbonImmutable::instance($now))->setTimezone(config('app.timezone')),
                'ends_at' => $end->setTimezone(config('app.timezone')),
                'status' => WeeklyLeagueSeason::ACTIVE,
                // Toute la saison joue avec le même chrono : il change à l'ouverture d'une saison, jamais pendant.
                'timer' => WeeklyLeagueGame::TIMER_SHARED,
            ],
        );
    }
}
