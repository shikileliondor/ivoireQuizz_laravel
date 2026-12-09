<?php

namespace App\Http\Controllers\Api;

use App\Enums\GameConstants;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreGameSessionRequest;
use App\Models\GameplaySetting;
use App\Models\GameSession;
use App\Models\GameSessionAnswer;
use App\Models\Question;
use App\Services\Game\GameCelebrationService;
use App\Services\Game\RewardService;
use App\Services\Game\StreakService;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GameSessionController extends Controller
{
    public function store(StoreGameSessionRequest $request, StreakService $streaks, RewardService $rewards, GameCelebrationService $celebrations): JsonResponse
    {
        $input = $request->validated();
        $input['mode'] = $input['mode'] === 'mixed' ? 'chrono' : $input['mode'];
        $user = $request->user();
        $questionIds = collect($input['answers'])->pluck('question_id')->map(fn ($id): int => (int) $id);
        $questionsById = Question::with('answers')
            ->whereIn('id', $questionIds)->get()->keyBy('id');
        $playedAt = empty($input['played_at']) ? now() : Carbon::parse($input['played_at'])->setTimezone(config('app.timezone'));
        $clientId = $input['client_id'] ?? null;

        // Partie hors ligne renvoyée après une coupure : on rend celle déjà enregistrée, sans rien repayer.
        if ($clientId && $existing = $this->synced($user->id, $clientId)) {
            return $this->sessionResponse($existing, 200, 'Partie déjà enregistrée.', $celebrations->none($user));
        }

        $before = $celebrations->before($user);
        try {
            $session = $this->record($input, $user, $questionsById, $playedAt, $streaks, $rewards);
        } catch (UniqueConstraintViolationException $e) {
            return $this->sessionResponse($this->synced($user->id, (string) $clientId) ?? throw $e, 200, 'Partie déjà enregistrée.', $celebrations->none($user));
        }

        return $this->sessionResponse($session, 201, 'Session enregistrée avec succès.', $celebrations->after($user, $before));
    }

    private function synced(int $userId, string $clientId): ?GameSession
    {
        return GameSession::query()->where('user_id', $userId)->where('client_uuid', $clientId)->first();
    }

    private function record(array $input, User $user, EloquentCollection $questionsById, Carbon $playedAt, StreakService $streaks, RewardService $rewards): GameSession
    {
        return DB::transaction(function () use ($input, $user, $questionsById, $playedAt, $streaks, $rewards): GameSession {
            $session = GameSession::create([
                'user_id' => $user->id,
                'client_uuid' => $input['client_id'] ?? null,
                'played_offline' => ! empty($input['played_at']),
                'category_id' => $input['category_id'] ?? null,
                'mode' => $input['mode'] === 'category' ? 'level' : ($input['mode'] === 'daily' ? 'daily_challenge' : 'chrono'),
                'status' => 'completed',
                'total_questions' => count($input['answers']),
                'seconds_per_question' => $input['mode'] === 'chrono' ? (int) GameplaySetting::valueOf('chrono_seconds') : null,
                'gameplay_config' => GameplaySetting::snapshot(),
                'duration_seconds' => $input['duration_seconds'],
                'started_at' => $playedAt->copy()->subSeconds($input['duration_seconds']),
                'finished_at' => $playedAt,
                'completed_at' => $playedAt,
            ]);

            $correct = 0;
            $score = 0;
            $xp = 0;
            foreach ($input['answers'] as $answerData) {
                $question = $questionsById->get((int) $answerData['question_id']);
                abort_if(! $question, 422, 'Question invalide.');
                $selected = ! empty($answerData['selected_option_id'])
                    ? $question->answers->firstWhere('id', (int) $answerData['selected_option_id'])
                    : null;
                $isCorrect = (bool) ($selected?->is_correct);
                $points = $isCorrect ? (int) $question->points : 0;
                GameSessionAnswer::create([
                    'game_session_id' => $session->id,
                    'question_id' => $question->id,
                    'answer_id' => $selected?->id,
                    'is_correct' => $isCorrect,
                    'response_time' => (int) $answerData['response_time_seconds'],
                    'points_earned' => $points,
                    'xp_earned' => $isCorrect ? (int) ($question->xp_reward ?? 0) : 0,
                ]);
                if ($isCorrect) {
                    $correct++;
                    $score += $points;
                    $xp += (int) ($question->xp_reward ?? 0);
                }
            }

            $accuracy = round($correct / max(1, count($input['answers'])) * 100, 2);
            $won = count($input['answers']) >= RewardService::WIN_MIN_QUESTIONS && $accuracy >= RewardService::WIN_ACCURACY;
            $total = count($input['answers']);
            $winBonus = $won ? (int) GameplaySetting::valueOf('quick_win_coins') : 0;
            $coins = $rewards->addCappedGameCoins($user, $rewards->gameCoins($correct, $total, $winBonus), 'quick_game', $session->id);
            // Le bonus du quiz du jour ne vaut que le jour même : un quiz d'hier renvoyé aujourd'hui ne le prend pas.
            if ($input['mode'] === 'daily' && $playedAt->isToday()) {
                $coins += $rewards->addDailyCoins($user, 'daily_quiz_coins', 'daily_quiz', $session->id);
            }

            $session->update([
                'coins_earned' => $coins,
                'score' => $score,
                'points_earned' => $score,
                'bonus_score' => 0,
                'total_score' => $score,
                'xp_earned' => $xp,
                'correct_answers' => $correct,
                'wrong_answers' => count($input['answers']) - $correct,
                'accuracy' => $accuracy,
            ]);
            if ($score > 0) {
                $rewards->addPoints($user, $score, 'game_session', $session->id, 'Game score');
            }
            if ($xp > 0) {
                $rewards->addXp($user, $xp, 'game_session', $session->id, 'Game XP');
            }
            $user->increment('games_played');
            $streakCoins = $rewards->addStreakCoins($user, (int) $streaks->updateAfterGame($user, $playedAt)->current_streak);
            if ($streakCoins > 0) {
                $session->update(['coins_earned' => $coins + $streakCoins]);
            }

            return $session->fresh();
        });
    }

    /** @param  array  $celebration  unlocked_badges, streak, city_completed (GameCelebrationService) */
    private function sessionResponse(GameSession $session, int $status, string $message, array $celebration): JsonResponse
    {
        $session->load(['category', 'gameSessionAnswers.question.answers', 'gameSessionAnswers.answer']);
        $answers = $session->gameSessionAnswers->map(function (GameSessionAnswer $row): array {
            $correct = $row->question?->answers->firstWhere('is_correct', true);

            return [
                'question_id' => $row->question_id,
                'selected_option_id' => $row->answer_id,
                'is_correct' => $row->is_correct,
                'response_time_seconds' => $row->response_time,
                'question' => [
                    'question_text' => $row->question?->question_text,
                    'explanation' => $row->question?->explanation,
                ],
                'selected_option' => $row->answer ? ['option_text' => $row->answer->answer_text] : null,
                'correct_option' => $correct ? ['id' => $correct->id, 'option_text' => $correct->answer_text] : null,
                'points_earned' => $row->points_earned,
            ];
        })->values();

        return response()->json(['success' => true, 'data' => [
            'id' => $session->id,
            'category' => $session->category,
            'mode' => match ($session->mode) {
                'level' => 'category',
                'daily_challenge' => 'daily',
                default => 'chrono',
            },
            'client_id' => $session->client_uuid,
            'score' => $session->score,
            'bonus_score' => $session->bonus_score,
            'total_score' => $session->total_score,
            'xp_earned' => $session->xp_earned,
            'coins_earned' => $session->coins_earned,
            'gems_earned' => $session->gems_earned,
            'rewards' => [
                'xp' => $session->xp_earned,
                'coins' => $session->coins_earned,
                'gems' => $session->gems_earned,
            ],
            'correct_answers' => $session->correct_answers,
            'total_questions' => $session->total_questions,
            'duration_seconds' => $session->duration_seconds,
            'completed_at' => $session->completed_at?->toISOString(),
            'answers' => $answers,
            ...$celebration,
        ], 'message' => $message], $status);
    }

    public function index(Request $request): JsonResponse
    {
        // Les défis entre amis ont leur propre liste (GET /api/challenges) : l'app ne connaît pas ce mode ici.
        $sessions = GameSession::where('user_id', $request->user()->id)
            ->where('mode', '!=', GameConstants::MODE_FRIEND_CHALLENGE)
            ->with('category:id,name')->latest()->limit(50)->get();

        return response()->json(['success' => true, 'data' => $sessions]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $session = GameSession::where('user_id', $request->user()->id)
            ->with(['category', 'gameSessionAnswers.question.answers', 'gameSessionAnswers.answer'])
            ->findOrFail($id);

        return response()->json(['success' => true, 'data' => $session]);
    }
}
