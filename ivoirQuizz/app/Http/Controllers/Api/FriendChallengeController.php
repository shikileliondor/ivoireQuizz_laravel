<?php

namespace App\Http\Controllers\Api;

use App\Enums\GameConstants;
use App\Http\Controllers\Controller;
use App\Models\Friendship;
use App\Models\GameplaySetting;
use App\Models\GameSession;
use App\Models\GameSessionAnswer;
use App\Models\Question;
use App\Models\User;
use App\Services\Game\RewardService;
use App\Services\Game\StreakService;
use App\Services\Notifications\PushSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class FriendChallengeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $challenges = DB::table('friend_challenges as c')
            ->join('users as challenger', 'challenger.id', '=', 'c.challenger_id')
            ->join('users as opponent', 'opponent.id', '=', 'c.opponent_id')
            ->where(fn ($q) => $q->where('c.challenger_id', $userId)->orWhere('c.opponent_id', $userId))
            ->orderByDesc('c.created_at')
            ->limit(50)
            ->get(['c.code', 'c.status', 'c.challenger_id', 'c.opponent_id', 'c.challenger_score', 'c.opponent_score', 'challenger.name as challenger_name', 'opponent.name as opponent_name', 'challenger.pseudo as challenger_pseudo', 'opponent.pseudo as opponent_pseudo', 'c.created_at']);

        return response()->json(['success' => true, 'data' => ['challenges' => $challenges]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'opponent_id' => ['required', 'integer', 'exists:users,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
        ])->validate();
        $challenger = $request->user();
        $opponentId = (int) $data['opponent_id'];
        if ($opponentId === (int) $challenger->id || ! $this->areFriends((int) $challenger->id, $opponentId)) {
            return response()->json(['success' => false, 'message' => 'Un défi est possible uniquement avec un ami accepté.'], 422);
        }

        $questions = Question::query()->quickPlay()->where('is_active', true)->displayable()
            ->when(! empty($data['category_id']), fn ($q) => $q->where('category_id', $data['category_id']), fn ($q) => $q->withoutLogos())
            ->with(['answers:id,question_id,answer_text,is_correct,order'])
            ->inRandomOrder()->limit(10)->get();
        if ($questions->count() !== 10) {
            return response()->json(['success' => false, 'message' => 'Il faut 10 questions actives pour créer ce défi.'], 422);
        }

        do {
            $code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        } while (DB::table('friend_challenges')->where('code', $code)->exists());

        DB::table('friend_challenges')->insert([
            'code' => $code, 'challenger_id' => $challenger->id, 'opponent_id' => $opponentId,
            'category_id' => $data['category_id'] ?? null,
            'question_ids' => json_encode($questions->modelKeys()), 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $opponent = User::query()->find($opponentId);
        if ($opponent) {
            app(PushSender::class)->notify($opponent, 'challenge_received', ['ami' => $challenger->publicName(), 'code' => $code], ['code' => $code]);
        }

        return response()->json(['success' => true, 'data' => ['code' => $code, 'questions' => $this->formatQuestions($questions), 'status' => 'pending']], 201);
    }

    public function show(Request $request, string $code): JsonResponse
    {
        $challenge = DB::table('friend_challenges')->where('code', strtoupper($code))->first();
        if (! $challenge) {
            return response()->json(['success' => false, 'message' => 'Défi introuvable.'], 404);
        }
        if (! in_array((int) $request->user()->id, [(int) $challenge->challenger_id, (int) $challenge->opponent_id], true)) {
            return response()->json(['success' => false, 'message' => 'Ce défi ne vous est pas destiné.'], 403);
        }
        $questions = Question::query()->whereIn('id', json_decode($challenge->question_ids, true) ?: [])
            ->with(['answers:id,question_id,answer_text,is_correct,order'])->get()
            ->sortBy(fn ($q) => array_search($q->id, json_decode($challenge->question_ids, true), true))->values();
        $players = User::withTrashed()
            ->whereIn('id', [$challenge->challenger_id, $challenge->opponent_id])
            ->get(['id', 'name', 'pseudo', 'avatar_id'])
            ->keyBy('id');

        return response()->json(['success' => true, 'data' => [
            'code' => $challenge->code,
            'status' => $challenge->status,
            'challenger' => $this->formatPlayer($players->get($challenge->challenger_id)),
            'opponent' => $this->formatPlayer($players->get($challenge->opponent_id)),
            'questions' => $this->formatQuestions($questions),
            'challenger_score' => $challenge->challenger_score,
            'opponent_score' => $challenge->opponent_score,
        ]]);
    }

    /** @return array{id: int, name: string, pseudo: ?string, avatar_id: ?int}|null */
    private function formatPlayer(?User $player): ?array
    {
        return $player ? [
            'id' => (int) $player->id,
            'name' => $player->name,
            'pseudo' => $player->pseudo,
            'avatar_id' => $player->avatar_id,
        ] : null;
    }

    public function submit(Request $request, string $code, RewardService $rewards, StreakService $streaks): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'answers' => ['required', 'array', 'size:10'],
            'answers.*.question_id' => ['required', 'integer'],
            'answers.*.answer_id' => ['nullable', 'integer'],
            'answers.*.response_time' => ['required', 'integer', 'min:0', 'max:30'],
        ])->validate();

        return DB::transaction(function () use ($request, $code, $data, $rewards, $streaks): JsonResponse {
            $challenge = DB::table('friend_challenges')->where('code', strtoupper($code))->lockForUpdate()->first();
            if (! $challenge) {
                return response()->json(['success' => false, 'message' => 'Défi introuvable.'], 404);
            }
            $userId = (int) $request->user()->id;
            $isChallenger = $userId === (int) $challenge->challenger_id;
            if (! $isChallenger && $userId !== (int) $challenge->opponent_id) {
                return response()->json(['success' => false, 'message' => 'Ce défi ne vous est pas destiné.'], 403);
            }
            $scoreColumn = $isChallenger ? 'challenger_score' : 'opponent_score';
            if ($challenge->{$scoreColumn} !== null) {
                return response()->json(['success' => false, 'message' => 'Votre score a déjà été enregistré.'], 409);
            }
            $questionIds = json_decode($challenge->question_ids, true) ?: [];
            if (array_values(array_unique(array_map(fn ($a) => (int) $a['question_id'], $data['answers']))) !== array_values(array_map('intval', $questionIds))) {
                return response()->json(['success' => false, 'message' => 'Les réponses ne correspondent pas au quiz du défi.'], 422);
            }
            $correct = 0;
            $score = 0;
            $rows = [];
            $questionPoints = Question::query()->whereIn('id', $questionIds)->pluck('points', 'id');
            foreach ($data['answers'] as $answer) {
                $option = ! empty($answer['answer_id']) ? DB::table('answers')->where('id', $answer['answer_id'])->where('question_id', $answer['question_id'])->first() : null;
                $isCorrect = $option && $option->is_correct;
                $points = $isCorrect ? (int) ($questionPoints[$answer['question_id']] ?? 0) : 0;
                if ($isCorrect) {
                    $correct++;
                    $score += $points;
                }
                $rows[] = ['question_id' => (int) $answer['question_id'], 'answer_id' => $option?->id, 'is_correct' => $isCorrect, 'response_time' => (int) $answer['response_time'], 'points_earned' => $points];
            }
            $updates = [$scoreColumn => $score, $isChallenger ? 'challenger_correct' : 'opponent_correct' => $correct, $isChallenger ? 'challenger_answers' : 'opponent_answers' => json_encode($data['answers']), 'updated_at' => now()];
            $otherScore = $isChallenger ? $challenge->opponent_score : $challenge->challenger_score;
            if ($otherScore !== null) {
                $updates['status'] = 'completed';
            } else {
                $updates['status'] = 'in_progress';
            }
            DB::table('friend_challenges')->where('id', $challenge->id)->update($updates);
            $updated = DB::table('friend_challenges')->where('id', $challenge->id)->first();
            $this->recordGame($request->user(), $updated, $rows, $correct, $score);
            // Comme une partie de Ligue : la série avance, sans pièces de série.
            $streaks->updateAfterGame($request->user());
            // Pièces de sa partie (bonnes réponses, sans-faute), dès qu'on a joué.
            $coins = $rewards->addCappedGameCoins($request->user(), $rewards->gameCoins($correct, count($data['answers']), 0), 'friend_challenge', (int) $updated->id);
            if ($updated->status === 'completed') {
                DB::afterCommit(fn () => $this->notifyResult($updated, $request->user()));
                // Le gagnant reçoit le bonus de victoire, qu'il ait fini en premier ou non ; rien en cas d'égalité.
                $winnerId = (int) $updated->challenger_score === (int) $updated->opponent_score ? null
                    : ((int) $updated->challenger_score > (int) $updated->opponent_score ? (int) $updated->challenger_id : (int) $updated->opponent_id);
                $winner = $winnerId !== null ? User::query()->find($winnerId) : null;
                $bonus = $winner ? $rewards->addCappedGameCoins($winner, (int) GameplaySetting::valueOf('challenge_win_coins'), 'friend_challenge', (int) $updated->id) : 0;
                $coins += $winnerId === $userId ? $bonus : 0;
            }

            return response()->json(['success' => true, 'data' => ['code' => $updated->code, 'status' => $updated->status, 'your_score' => $score, 'your_correct' => $correct, 'coins_earned' => $coins, 'challenger_score' => $updated->challenger_score, 'opponent_score' => $updated->opponent_score, 'winner_id' => $updated->status === 'completed' ? ((int) $updated->challenger_score === (int) $updated->opponent_score ? null : ((int) $updated->challenger_score > (int) $updated->opponent_score ? (int) $updated->challenger_id : (int) $updated->opponent_id)) : null]]);
        });
    }

    /**
     * Le défi joué compte comme une partie : profil, badges, objectifs et classements (PlayerStatsService).
     * Rien n'est versé ici : les pièces du défi sont données par submit().
     *
     * @param  list<array{question_id: int, answer_id: int|null, is_correct: bool, response_time: int, points_earned: int}>  $rows
     */
    private function recordGame(User $user, object $challenge, array $rows, int $correct, int $score): void
    {
        $total = count($rows);
        $session = GameSession::query()->create([
            'user_id' => $user->id,
            'category_id' => $challenge->category_id,
            'mode' => GameConstants::MODE_FRIEND_CHALLENGE,
            'status' => GameConstants::STATUS_COMPLETED,
            'total_questions' => $total,
            'correct_answers' => $correct,
            'wrong_answers' => $total - $correct,
            'accuracy' => round($correct / max(1, $total) * 100, 2),
            'score' => $score,
            'points_earned' => $score,
            'total_score' => $score,
            'started_at' => now()->subSeconds(array_sum(array_column($rows, 'response_time'))),
            'finished_at' => now(),
        ]);
        foreach ($rows as $row) {
            GameSessionAnswer::query()->create(['game_session_id' => $session->id, ...$row]);
        }
        $user->increment('games_played');
    }

    /** Le défi est terminé : l'autre joueur apprend le résultat, vu de son côté. */
    private function notifyResult(object $challenge, User $finisher): void
    {
        $finisherIsChallenger = (int) $finisher->id === (int) $challenge->challenger_id;
        $other = User::query()->find($finisherIsChallenger ? $challenge->opponent_id : $challenge->challenger_id);
        if (! $other) {
            return;
        }

        $theirScore = (int) ($finisherIsChallenger ? $challenge->opponent_score : $challenge->challenger_score);
        $finisherScore = (int) ($finisherIsChallenger ? $challenge->challenger_score : $challenge->opponent_score);

        app(PushSender::class)->notify(
            $other,
            'challenge_result',
            ['ami' => $finisher->publicName(), 'score_toi' => $theirScore, 'score_ami' => $finisherScore],
            ['code' => $challenge->code],
            match ($theirScore <=> $finisherScore) {
                1 => 'win',
                -1 => 'lose',
                default => 'draw',
            },
        );
    }

    private function areFriends(int $a, int $b): bool
    {
        return Friendship::query()->accepted()->where(fn ($q) => $q->where('requester_id', $a)->where('receiver_id', $b)->orWhere('requester_id', $b)->where('receiver_id', $a))->exists();
    }

    private function formatQuestions($questions): array
    {
        return $questions->map(fn ($q) => [
            'id' => $q->id, 'question_text' => $q->question_text ?? $q->text ?? $q->title ?? '',
            'image_url' => $q->imageUrl(),
            'points' => (int) $q->points,
            'explanation' => $q->explanation, 'difficulty' => $q->difficulty ?? 1,
            'options' => $q->answers->shuffle()->values()->map(fn ($a) => ['id' => $a->id, 'option_text' => $a->answer_text, 'is_correct' => (bool) $a->is_correct])->all(),
        ])->all();
    }
}
