<?php

namespace App\Services\Game;

use App\Enums\GameConstants;
use App\Exceptions\Game\InvalidAnswerException;
use App\Exceptions\Game\LevelLockedException;
use App\Models\City;
use App\Models\GameplaySetting;
use App\Models\GameSession;
use App\Models\Level;
use App\Models\Question;
use App\Models\User;
use App\Models\UserCityProgress;
use App\Models\UserLevelProgress;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Campagne hors ligne, limitée à une ville débloquée : l'app télécharge la ville (questions et bonnes
 * réponses comprises), joue sans réseau, puis renvoie chaque partie. Le serveur la rejoue alors par le
 * circuit normal (start → answer → finish) : vies, déblocages et récompenses suivent les mêmes règles.
 */
class OfflineCampaignService
{
    public function __construct(
        private GameSessionService $sessions,
        private AnswerQuestionService $answers,
        private FinishGameSessionService $finisher,
        private LifeService $lives,
        private ProgressionService $progression,
    ) {}

    public function pack(User $user, City $city): array
    {
        $this->progression->initializeForUser($user);
        $unlocked = $city->is_active && UserCityProgress::query()->where('user_id', $user->id)->where('city_id', $city->id)->where('is_unlocked', true)->exists();
        if (! $unlocked) {
            throw new LevelLockedException('This city is locked.');
        }

        $levels = $city->levels()->where('is_active', true)->orderBy('order')->orderBy('id')->with([
            'questions' => fn ($query) => $query->where('is_active', true)->withoutLogos()->orderBy('id')
                ->with(['answers' => fn ($answers) => $answers->orderBy('order')]),
        ])->get();
        $progress = UserLevelProgress::query()->where('user_id', $user->id)->whereIn('level_id', $levels->pluck('id'))->get()->keyBy('level_id');
        $life = $this->lives->regenerate($user);
        $config = GameplaySetting::snapshot();

        return [
            'generated_at' => now()->toISOString(),
            'city' => ['id' => $city->id, 'name' => $city->name, 'slug' => $city->slug, 'region_id' => $city->region_id],
            'lives' => [
                'lives' => (int) $life->lives,
                'max_lives' => (int) $life->max_lives,
                'next_life_at' => $life->next_life_at?->toISOString(),
                'regeneration_minutes' => GameConstants::LIFE_REGENERATION_MINUTES,
            ],
            'chrono' => ['questions' => (int) $config['chrono_questions'], 'seconds_per_question' => (int) $config['chrono_seconds']],
            'levels' => $levels->map(fn (Level $level): array => [
                'id' => $level->id,
                'title' => $level->title,
                'slug' => $level->slug,
                'order' => (int) $level->order,
                'is_boss' => (bool) $level->is_boss,
                'passing_score' => (float) $level->passing_score,
                'rewards' => ['xp' => (int) $level->xp_reward, 'coins' => (int) $level->coins_reward, 'gems' => (int) $level->gems_reward],
                'is_unlocked' => (bool) $progress->get($level->id)?->is_unlocked,
                'is_completed' => (bool) $progress->get($level->id)?->is_completed,
                'stars' => (int) $progress->get($level->id)?->stars,
                'questions' => $level->questions->map(fn (Question $question): array => [
                    'id' => $question->id,
                    'question' => $question->question_text,
                    'type' => $question->type,
                    'image_url' => $question->imageUrl(),
                    'difficulty' => $question->difficulty,
                    'points' => (int) $question->points,
                    'xp_reward' => (int) $question->xp_reward,
                    'time_limit' => (int) $question->time_limit,
                    'explanation' => $question->explanation,
                    'answers' => $question->answers->map(fn ($answer): array => [
                        'id' => $answer->id,
                        'text' => $answer->answer_text,
                        'order' => (int) $answer->order,
                        'is_correct' => (bool) $answer->is_correct,
                    ])->values(),
                ])->values(),
            ])->values(),
        ];
    }

    /**
     * Rejoue une partie hors ligne. Renvoie [session, déjà_synchronisée].
     *
     * @param  array{client_id: string, level_id: int, mode?: string, played_at: CarbonInterface, answers: list<array{question_id: int, answer_id?: int|null, response_time: int}>}  $data
     * @return array{0: GameSession, 1: bool}
     */
    public function replay(User $user, array $data): array
    {
        if ($existing = $this->synced($user, $data['client_id'])) {
            return [$existing, true];
        }

        try {
            return [DB::transaction(fn (): GameSession => $this->play($user, $data)), false];
        } catch (UniqueConstraintViolationException $e) {
            // Deux envois simultanés de la même partie : le premier a gagné.
            return [$this->synced($user, $data['client_id']) ?? throw $e, true];
        }
    }

    private function play(User $user, array $data): GameSession
    {
        $level = Level::query()->findOrFail($data['level_id']);
        $session = $this->sessions->start($user, $level, $data['mode'] ?? 'level');
        $rows = collect($data['answers'])->values();
        $questions = Question::query()->with('answers')->whereIn('id', $rows->pluck('question_id'))->get()->keyBy('id');

        // Le tirage hors ligne vient du paquet téléchargé : la ville a pu changer depuis, on garde ses questions
        // tant qu'elles sont de ce niveau et en couvrent au moins la moitié.
        if ($rows->count() < (int) ceil($session->total_questions / 2)
            || $questions->count() !== $rows->count()
            || $questions->contains(fn (Question $question): bool => (int) $question->level_id !== (int) $level->id)) {
            throw new InvalidAnswerException('Offline answers do not match the level.');
        }

        $session->update(['total_questions' => $rows->count(), 'client_uuid' => $data['client_id'], 'played_offline' => true]);
        $session->questions()->attach($rows->mapWithKeys(fn (array $row, int $i): array => [(int) $row['question_id'] => ['position' => $i + 1]])->all());

        foreach ($rows as $row) {
            $question = $questions->get((int) $row['question_id']);
            $answer = empty($row['answer_id']) ? null : $question->answers->firstWhere('id', (int) $row['answer_id']);
            if (! empty($row['answer_id']) && ! $answer) {
                throw new InvalidAnswerException('Answer does not belong to this question.');
            }
            $this->answers->submitAnswer($session, $question, $answer, (int) $row['response_time']);
        }

        $session = $this->finisher->finish($session, $data['played_at']);
        $session->update([
            'started_at' => $data['played_at']->copy()->subSeconds((int) $rows->sum('response_time')),
            'finished_at' => $data['played_at'],
        ]);

        return $session->refresh();
    }

    private function synced(User $user, string $clientId): ?GameSession
    {
        return GameSession::query()->where('user_id', $user->id)->where('client_uuid', $clientId)->first();
    }
}
