<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Game\InsufficientCoinsException;
use App\Exceptions\Game\LeagueGameException;
use App\Http\Controllers\Api\V1\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Game\AnswerLeagueQuestionRequest;
use App\Models\GameplaySetting;
use App\Models\Question;
use App\Models\WeeklyLeagueAnswer;
use App\Models\WeeklyLeagueGame;
use App\Services\Game\CollectionService;
use App\Services\Game\GameCelebrationService;
use App\Services\Game\PlayerStatsService;
use App\Services\League\LeagueGameService;
use App\Services\League\LeagueSeasonService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mode Ligue (GET /league, POST /league/games…). Format lu tel quel par l'app : ne renommer ni
 * déplacer aucun champ. Les anciennes routes /league/current et /league/ranking sont ailleurs.
 */
class WeeklyLeagueController extends Controller
{
    use ApiResponse;

    public function show(Request $request, LeagueSeasonService $seasons): JsonResponse
    {
        return $this->success('Ligue.', $seasons->standing($request->user()));
    }

    public function start(Request $request, LeagueGameService $games, CollectionService $collection): JsonResponse
    {
        try {
            $game = $games->start($request->user());
        } catch (LeagueGameException $e) {
            return $this->refuse($e);
        }

        return $this->success('Partie de Ligue démarrée.', [
            'game_id' => $game->id,
            // Chrono partagé : temps de départ de toute la partie ; chrono par question : temps de chaque question.
            'seconds_per_question' => $game->seconds_per_question,
            ...$this->rules($game),
            'helpers' => $this->helpers($game),
            // Solde affiché dès le départ : l'app sait sans appel si un indice est payable.
            'coins_balance' => (int) $request->user()->coins,
            // Carte de la Collection à viser, montrée pendant le compte à rebours (null : toutes gagnées).
            'next_card' => $collection->summary($request->user())['next_card'],
            // Jamais la bonne réponse ni le texte de l'indice ici : le serveur les donne à la demande.
            'questions' => $game->questions->map(fn (Question $question): array => [
                'id' => $question->id,
                'text' => $question->question_text,
                'image_url' => $question->imageUrl(),
                'has_hint' => filled($question->hint),
                'options' => $question->answers->shuffle()->values()->map(fn ($option): array => [
                    'id' => $option->id,
                    'text' => $option->answer_text,
                ])->all(),
            ])->all(),
        ], 201);
    }

    public function answer(AnswerLeagueQuestionRequest $request, int $game, LeagueGameService $games): JsonResponse
    {
        try {
            return $this->success('Réponse enregistrée.', $games->answer($request->user(), $game, $request->validated()));
        } catch (LeagueGameException $e) {
            return $this->refuse($e);
        }
    }

    /** Chrono partagé : indice d'une question, payé en pièces ; le chrono s'arrête pendant la lecture. */
    public function hint(Request $request, int $game, int $question, LeagueGameService $games): JsonResponse
    {
        try {
            return $this->success('Indice acheté.', $games->hint($request->user(), $game, $question));
        } catch (LeagueGameException $e) {
            return $this->refuse($e);
        } catch (InsufficientCoinsException $e) {
            return $this->error($e->getMessage(), ['reason' => 'insufficient_coins'], 422);
        }
    }

    /** Chrono partagé : images chargées, première question affichée, le chrono part (LeagueGameService::ready). */
    public function ready(Request $request, int $game, LeagueGameService $games): JsonResponse
    {
        $ready = $games->ready($request->user(), $game);

        return $this->success('Chrono démarré.', ['game_id' => $ready->id, 'remaining_ms' => $ready->remaining_ms]);
    }

    public function finish(Request $request, int $game, LeagueGameService $games, GameCelebrationService $celebrations): JsonResponse
    {
        $result = $games->finish($request->user(), $game);
        // Partie close par la saison avant que le joueur la termine : rien à fêter.
        $celebration = $result->celebration ?? $celebrations->none($request->user());

        return $this->success('Partie de Ligue terminée.', [
            ...$this->result($result),
            ...$celebration,
            // Cartes de la Collection gagnées par cette partie (« Nouvelle carte ! »), avec leur histoire.
            'unlocked_cards' => $celebration['unlocked_cards'] ?? [],
            // Albums complétés par ces cartes, avec les pièces versées (« Album complet ! »).
            'completed_albums' => $celebration['completed_albums'] ?? [],
            'recap' => $this->recap($result),
        ]);
    }

    /**
     * Historique des parties de Ligue jouées (au moins une réponse), la plus récente d'abord. Reste lisible
     * si la Ligue est désactivée ensuite : ces parties comptent toujours dans les statistiques du profil.
     */
    public function history(Request $request, PlayerStatsService $stats): JsonResponse
    {
        $games = $stats->finishedLeagueGames($request->user())
            ->orderByDesc('weekly_league_games.finished_at')->orderByDesc('weekly_league_games.id')
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 50));

        return $this->success('Historique des parties de Ligue.', [
            'games' => $games->getCollection()->map(fn (WeeklyLeagueGame $game): array => [
                'game_id' => $game->id,
                'finished_at' => $game->finished_at?->utc()->toIso8601ZuluString(),
                ...$this->result($game),
            ])->all(),
            'current_page' => $games->currentPage(),
            'last_page' => $games->lastPage(),
            'total' => $games->total(),
        ]);
    }

    private function result(WeeklyLeagueGame $game): array
    {
        return [
            'correct_answers' => $game->correct_answers,
            'total_questions' => $game->total_questions,
            'league_points' => $game->league_points,
            'total_points' => $game->total_points,
            'rank_before' => $game->rank_before,
            'rank_after' => $game->rank_after,
            'group_size' => $game->group_size,
            'timer' => $game->timer,
            // Chrono partagé : points des secondes restantes (compris dans league_points) et secondes restantes.
            'time_bonus_points' => (int) $game->time_bonus_points,
            'remaining_seconds' => $game->usesSharedTimer() ? intdiv((int) $game->remaining_ms, 1000) : null,
        ];
    }

    /** Règles de la partie, pour l'app : chrono partagé ou par question. */
    private function rules(WeeklyLeagueGame $game): array
    {
        return [
            'timer' => $game->timer,
            'start_seconds' => $game->usesSharedTimer() ? intdiv((int) $game->remaining_ms, 1000) : null,
            'bonus_seconds' => $game->usesSharedTimer() ? intdiv((int) $game->bonus_ms, 1000) : null,
            'points_per_correct' => $game->points_per_correct,
            'points_per_second' => $game->points_per_second,
        ];
    }

    /**
     * Aides de la partie, au format des autres modes. Chrono partagé seulement. Indice payant avec pause du chrono,
     * sur les questions qui en ont un (has_hint). « Passer » est gratuit : l'app renvoie la question en fin de
     * partie, le joueur y revient s'il reste du temps.
     */
    private function helpers(WeeklyLeagueGame $game): array
    {
        $shared = $game->usesSharedTimer();
        $hint = $shared && $game->hint_cost !== null && $game->questions->contains(fn (Question $question): bool => filled($question->hint));

        return [
            'hint' => ['available' => $hint, 'price' => (int) $game->hint_cost],
            'skip' => ['available' => $shared && (bool) GameplaySetting::valueOf('skip_enabled'), 'price' => 0],
            'pause_on_hint' => $hint && (int) $game->hint_pause_ms > 0,
            'pause_seconds' => $hint ? intdiv((int) $game->hint_pause_ms, 1000) : 0,
        ];
    }

    /**
     * Récapitulatif de fin : chaque question dans l'ordre, la réponse du joueur, la bonne réponse et, pour une
     * bonne réponse, la carte de la Collection qu'elle a fait avancer.
     */
    private function recap(WeeklyLeagueGame $game): array
    {
        $collection = app(CollectionService::class);

        return $game->answers()->with(['question.answers', 'collectible'])->orderBy('position')->get()->map(function (WeeklyLeagueAnswer $row) use ($collection): array {
            $options = $row->question?->answers ?? collect();
            $correct = $options->where('is_correct', true)->sortBy([['order', 'asc'], ['id', 'asc']])->first();
            $chosen = $row->option_id ? $options->firstWhere('id', $row->option_id) : null;

            return [
                'question_id' => $row->question_id,
                'text' => $row->question?->question_text,
                'image_url' => $row->question?->imageUrl(),
                'answered' => $row->answered_at !== null,
                'is_correct' => (bool) $row->is_correct,
                'points' => (int) $row->points,
                'hint_used' => $row->hint_at !== null,
                'your_option' => $chosen ? ['id' => $chosen->id, 'text' => $chosen->answer_text] : null,
                'correct_option' => $correct ? ['id' => $correct->id, 'text' => $correct->answer_text] : null,
                'card' => $row->collectible && $row->card_progress !== null ? $collection->progress($row->collectible, $row->card_progress) : null,
            ];
        })->all();
    }

    private function refuse(LeagueGameException $e): JsonResponse
    {
        return $this->error($e->getMessage(), ['reason' => $e->reason], $e->status);
    }
}
