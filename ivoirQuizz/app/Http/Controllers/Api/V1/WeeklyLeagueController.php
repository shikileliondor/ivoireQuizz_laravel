<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Game\LeagueGameException;
use App\Http\Controllers\Api\V1\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Game\AnswerLeagueQuestionRequest;
use App\Models\Question;
use App\Models\WeeklyLeagueGame;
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

    public function start(Request $request, LeagueGameService $games): JsonResponse
    {
        try {
            $game = $games->start($request->user());
        } catch (LeagueGameException $e) {
            return $this->refuse($e);
        }

        return $this->success('Partie de Ligue démarrée.', [
            'game_id' => $game->id,
            'seconds_per_question' => $game->seconds_per_question,
            // Jamais la bonne réponse ici : le serveur la donne après la réponse du joueur.
            'questions' => $game->questions->map(fn (Question $question): array => [
                'id' => $question->id,
                'text' => $question->question_text,
                'image_url' => $question->imageUrl(),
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

    public function finish(Request $request, int $game, LeagueGameService $games, GameCelebrationService $celebrations): JsonResponse
    {
        $result = $games->finish($request->user(), $game);

        return $this->success('Partie de Ligue terminée.', [
            ...$this->result($result),
            // Partie close par la saison avant que le joueur la termine : rien à fêter.
            ...($result->celebration ?? $celebrations->none($request->user())),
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
        ];
    }

    private function refuse(LeagueGameException $e): JsonResponse
    {
        return $this->error($e->getMessage(), ['reason' => $e->reason], $e->status);
    }
}
