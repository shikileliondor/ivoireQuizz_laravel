<?php

namespace App\Services\League;

use App\Exceptions\Game\LeagueGameException;
use App\Models\Answer;
use App\Models\GameplaySetting;
use App\Models\Question;
use App\Models\User;
use App\Models\WeeklyLeagueAnswer;
use App\Models\WeeklyLeagueGame;
use App\Models\WeeklyLeagueSeason;
use App\Services\Game\GameCelebrationService;
use App\Services\Game\StreakService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Parties du mode Ligue. Le serveur garde les bonnes réponses et chronomètre : il ne révèle la bonne
 * option qu'après la réponse, et ne paie pas une réponse dont le temps annoncé ne colle pas au sien.
 */
class LeagueGameService
{
    /**
     * Temps accordé entre deux réponses en plus du temps de la question : réseau, affichage de la
     * correction, chargement de l'image suivante. Au-delà, la réponse vaut 0 point.
     */
    public const GRACE_MS = 15000;

    /** L'app ne peut pas annoncer plus de temps que le serveur n'en a mesuré (marge d'arrondi). */
    public const CLOCK_TOLERANCE_MS = 1000;

    /**
     * Chrono partagé : écart toléré entre le temps annoncé par l'app et celui mesuré par le serveur (réseau,
     * réponses envoyées l'une après l'autre). Au-delà, c'est le temps du serveur, moins cette marge, qui est retiré.
     */
    public const NETWORK_ALLOWANCE_MS = 3000;

    /** Chrono partagé : temps laissé à l'app pour charger les images avant que le chrono parte de toute façon. */
    public const PRELOAD_MAX_MS = 30000;

    public function __construct(
        private LeagueSeasonService $seasons,
        private StreakService $streaks,
        private GameCelebrationService $celebrations,
    ) {}

    /** Démarre une partie ; la première de la semaine place le joueur dans un groupe. */
    public function start(User $user): WeeklyLeagueGame
    {
        // Une partie laissée en plan compte avec ses réponses avant d'en ouvrir une autre.
        WeeklyLeagueGame::query()->where('user_id', $user->id)->where('status', WeeklyLeagueGame::STARTED)
            ->get()->each(fn (WeeklyLeagueGame $game) => $this->seasons->settle($game));

        $settings = GameplaySetting::section('league');
        // Deux essais : la saison peut se clore entre sa lecture et la transaction.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $season = $this->seasons->current();
            $game = DB::transaction(function () use ($user, $season, $settings): ?WeeklyLeagueGame {
                $season = WeeklyLeagueSeason::query()->whereKey($season->id)->sharedLock()->first();
                if (! $season?->isActive() || $season->ends_at->isPast()) {
                    return null;
                }

                $player = $this->seasons->join($user, $season, $settings);
                $questions = $this->draw($user, $season, (int) $settings['league_questions_per_game']);
                if ($questions->isEmpty()) {
                    throw LeagueGameException::noQuestions();
                }

                // Les règles de la partie sont celles de sa saison, copiées pour ne plus bouger même si l'admin les change.
                $shared = ($season->timer ?? WeeklyLeagueGame::TIMER_PER_QUESTION) === WeeklyLeagueGame::TIMER_SHARED;
                $game = WeeklyLeagueGame::query()->create([
                    'user_id' => $user->id,
                    'season_id' => $season->id,
                    'player_id' => $player->id,
                    'status' => WeeklyLeagueGame::STARTED,
                    'timer' => $shared ? WeeklyLeagueGame::TIMER_SHARED : WeeklyLeagueGame::TIMER_PER_QUESTION,
                    // Chrono partagé : temps de départ de la partie (lu tel quel par une ancienne version de l'app).
                    'seconds_per_question' => (int) $settings[$shared ? 'league_start_seconds' : 'league_seconds_per_question'],
                    'points_per_correct' => (int) $settings['league_points_per_correct'],
                    'speed_bonus_max' => $shared ? 0 : (int) $settings['league_speed_bonus_max'],
                    'bonus_ms' => $shared ? (int) $settings['league_bonus_seconds'] * 1000 : null,
                    'points_per_second' => $shared ? (int) $settings['league_points_per_second'] : null,
                    'remaining_ms' => $shared ? (int) $settings['league_start_seconds'] * 1000 : null,
                    'total_questions' => $questions->count(),
                    'clock_ms' => now()->getTimestampMs(),
                ]);
                $now = now();
                WeeklyLeagueAnswer::query()->insert($questions->values()->map(fn (Question $question, int $index): array => [
                    'game_id' => $game->id, 'question_id' => $question->id, 'position' => $index + 1, 'created_at' => $now, 'updated_at' => $now,
                ])->all());

                return $game->setRelation('questions', $questions->values());
            });
            if ($game) {
                return $game;
            }
        }

        throw new RuntimeException('No open league season.');
    }

    /**
     * Chrono par question : is_correct, correct_option_id, points_earned. Chrono partagé : en plus seconds_added,
     * remaining_ms et time_over (answerOnSharedTimer).
     *
     * @return array<string, mixed>
     */
    public function answer(User $user, int $gameId, array $data): array
    {
        $game = WeeklyLeagueGame::query()->where('user_id', $user->id)->findOrFail($gameId);

        return DB::transaction(function () use ($game, $data): array {
            $game = WeeklyLeagueGame::query()->whereKey($game->id)->lockForUpdate()->firstOrFail();
            if ($game->isFinished()) {
                throw LeagueGameException::gameFinished();
            }
            $row = WeeklyLeagueAnswer::query()->where('game_id', $game->id)->where('question_id', $data['question_id'])->first()
                ?? throw ValidationException::withMessages(['question_id' => 'Cette question ne fait pas partie de la partie.']);
            if ($row->answered_at !== null) {
                throw LeagueGameException::alreadyAnswered();
            }

            $optionId = isset($data['option_id']) ? (int) $data['option_id'] : null;
            $option = $optionId === null ? null : Answer::query()->where('question_id', $row->question_id)->find($optionId)
                ?? throw ValidationException::withMessages(['option_id' => 'Cette option ne correspond pas à la question.']);
            $correctOptionId = Answer::query()->where('question_id', $row->question_id)->where('is_correct', true)->orderBy('order')->orderBy('id')->value('id');

            $nowMs = now()->getTimestampMs();
            $elapsed = max(0, $nowMs - $game->clock_ms);
            $time = (int) $data['time_ms'];
            if ($game->usesSharedTimer()) {
                return $this->answerOnSharedTimer($game, $row, $option, $optionId, $correctOptionId, $time, $elapsed, $nowMs);
            }
            $limit = $game->seconds_per_question * 1000;
            // Option null = temps écoulé ; temps dépassé = réponse fausse.
            $isCorrect = $option !== null && (bool) $option->is_correct && $time <= $limit;
            // Le serveur a mesuré trop de temps depuis la question précédente, ou moins que ce que l'app annonce.
            $coherent = $elapsed <= $limit + self::GRACE_MS && $time <= $elapsed + self::CLOCK_TOLERANCE_MS;
            $points = $isCorrect && $coherent
                ? $game->points_per_correct + (int) round($game->speed_bonus_max * ($limit - $time) / $limit)
                : 0;

            $row->update([
                'option_id' => $optionId,
                'is_correct' => $isCorrect,
                'time_ms' => $time,
                'server_elapsed_ms' => $elapsed,
                'points' => $points,
                'answered_at' => now(),
            ]);
            $game->update(['clock_ms' => $nowMs]);

            return ['is_correct' => $isCorrect, 'correct_option_id' => $correctOptionId, 'points_earned' => $points];
        });
    }

    /**
     * Chrono partagé. Le temps retiré du chrono est celui annoncé par l'app, ou celui mesuré par le serveur
     * depuis la réponse précédente moins NETWORK_ALLOWANCE_MS s'il est plus grand : annoncer 0 ms ne fige pas
     * le chrono. Une bonne réponse donnée à temps rapporte points_per_correct et rallonge le chrono de bonus_ms.
     * Chrono épuisé : la réponse est fausse et ne rapporte rien, même si l'option était la bonne.
     *
     * @return array{is_correct: bool, correct_option_id: int|null, points_earned: int, seconds_added: int, remaining_ms: int, time_over: bool}
     */
    private function answerOnSharedTimer(WeeklyLeagueGame $game, WeeklyLeagueAnswer $row, ?Answer $option, ?int $optionId, ?int $correctOptionId, int $time, int $elapsed, int $nowMs): array
    {
        $remaining = (int) $game->remaining_ms;
        $charged = max($time, $elapsed - self::NETWORK_ALLOWANCE_MS);
        $inTime = $remaining > 0 && $charged <= $remaining;
        $isCorrect = $option !== null && (bool) $option->is_correct && $inTime;
        // L'app ne peut pas annoncer plus de temps que le serveur n'en a mesuré.
        $paid = $isCorrect && $time <= $elapsed + self::CLOCK_TOLERANCE_MS;
        $added = $paid ? (int) $game->bonus_ms : 0;
        $remaining = max(0, $remaining - $charged) + $added;
        $points = $paid ? (int) $game->points_per_correct : 0;

        $row->update([
            'option_id' => $optionId,
            'is_correct' => $isCorrect,
            'time_ms' => $time,
            'server_elapsed_ms' => $elapsed,
            'charged_ms' => $charged,
            'remaining_ms' => $remaining,
            'points' => $points,
            'answered_at' => now(),
        ]);
        $game->update(['clock_ms' => $nowMs, 'remaining_ms' => $remaining]);

        return [
            'is_correct' => $isCorrect,
            'correct_option_id' => $correctOptionId,
            'points_earned' => $points,
            'seconds_added' => intdiv($added, 1000),
            'remaining_ms' => $remaining,
            'time_over' => $remaining === 0,
        ];
    }

    /**
     * Chrono partagé : l'app a chargé les images et affiche la première question, le chrono part maintenant.
     * Sans effet après la première réponse ou un second appel ; au plus tard PRELOAD_MAX_MS après le démarrage.
     */
    public function ready(User $user, int $gameId): WeeklyLeagueGame
    {
        $game = WeeklyLeagueGame::query()->where('user_id', $user->id)->findOrFail($gameId);

        return DB::transaction(function () use ($game): WeeklyLeagueGame {
            $game = WeeklyLeagueGame::query()->whereKey($game->id)->lockForUpdate()->firstOrFail();
            $answered = WeeklyLeagueAnswer::query()->where('game_id', $game->id)->whereNotNull('answered_at')->exists();
            if ($game->isFinished() || $game->ready_at !== null || $answered) {
                return $game;
            }
            // Avant toute réponse, clock_ms vaut encore l'heure du démarrage.
            $game->update(['ready_at' => now(), 'clock_ms' => min(now()->getTimestampMs(), $game->clock_ms + self::PRELOAD_MAX_MS)]);

            return $game;
        });
    }

    /**
     * Termine la partie et verse ses points ; un second appel renvoie le même résultat.
     * La partie terminée par le joueur compte pour sa série ; ses félicitations sont gardées sur la partie.
     */
    public function finish(User $user, int $gameId): WeeklyLeagueGame
    {
        $game = WeeklyLeagueGame::query()->where('user_id', $user->id)->findOrFail($gameId);
        if ($game->isFinished()) {
            return $game;
        }

        $before = $this->celebrations->before($user);
        $game = $this->seasons->settle($game);
        // Statut changé par cet appel : pas par un appel simultané, ni par la clôture de la saison.
        if ($game->wasChanged('status')) {
            $this->streaks->updateAfterGame($user);
            $game->update(['celebration' => $this->celebrations->after($user, $before)]);
        }

        return $game;
    }

    /**
     * Questions du lancement rapide (hors villes, sans logos, image présente), en priorité celles que le
     * joueur n'a pas encore vues en Ligue cette saison.
     */
    private function draw(User $user, WeeklyLeagueSeason $season, int $count): Collection
    {
        $seen = WeeklyLeagueAnswer::query()->select('question_id')->whereIn('game_id', WeeklyLeagueGame::query()
            ->select('id')->where('user_id', $user->id)->where('season_id', $season->id));
        $pick = fn (Builder $query, int $limit): Collection => $query->inRandomOrder()->limit($limit + 10)->get()
            ->filter(fn (Question $question): bool => $question->isDisplayable())->take($limit)->values();
        $bank = fn (): Builder => Question::query()->quickPlay()->where('is_active', true)->displayable()->withoutLogos()
            ->whereHas('answers', fn (Builder $answers) => $answers->where('is_correct', true))->with('answers');

        $questions = $pick($bank()->whereNotIn('id', $seen), $count);
        if ($questions->count() < $count) {
            $questions = $questions->concat($pick($bank()->whereIn('id', $seen)->whereNotIn('id', $questions->pluck('id')), $count - $questions->count()));
        }

        return $questions->values();
    }
}
