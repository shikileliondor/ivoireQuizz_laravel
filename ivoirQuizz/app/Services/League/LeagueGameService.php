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

                $game = WeeklyLeagueGame::query()->create([
                    'user_id' => $user->id,
                    'season_id' => $season->id,
                    'player_id' => $player->id,
                    'status' => WeeklyLeagueGame::STARTED,
                    'seconds_per_question' => (int) $settings['league_seconds_per_question'],
                    'points_per_correct' => (int) $settings['league_points_per_correct'],
                    'speed_bonus_max' => (int) $settings['league_speed_bonus_max'],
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

    /** @return array{is_correct: bool, correct_option_id: int|null, points_earned: int} */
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
            $limit = $game->seconds_per_question * 1000;
            $time = (int) $data['time_ms'];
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
