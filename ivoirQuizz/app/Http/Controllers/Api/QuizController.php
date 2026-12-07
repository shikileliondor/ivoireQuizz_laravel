<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GetQuizQuestionsRequest;
use App\Models\GameSession;
use App\Models\Question;
use App\Models\GameplaySetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class QuizController extends Controller
{
    public function getQuestions(GetQuizQuestionsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $query = Question::query()->quickPlay()->where('is_active', true)->displayable();

        if ($validated['mode'] === 'category') {
            $query->where('category_id', (int) $validated['category_id']);
        } else {
            $query->withoutLogos();
        }
        if (! empty($validated['difficulty'])) {
            $query->where('difficulty', $validated['difficulty']);
        }

        if ($validated['mode'] === 'daily') {
            // Same ten questions for every player throughout the local calendar day.
            $questions = $query->with('answers:id,question_id,answer_text,is_correct,order')
                ->orderBy('id')->get()->shuffle((int) now()->format('Ymd'))->take(10)->values();
        } else {
            $questions = $query->with('answers:id,question_id,answer_text,is_correct,order')
                ->inRandomOrder()->limit(10)->get();
        }

        $questions = $this->present($questions);

        $settings = GameplaySetting::snapshot();
        $session = DB::transaction(function () use ($request, $validated, $questions, $settings): GameSession {
            $session = GameSession::query()->create([
                'user_id' => $request->user()->id,
                'category_id' => $validated['mode'] === 'category' ? (int) $validated['category_id'] : null,
                'mode' => match ($validated['mode']) {
                    'chrono' => 'chrono',
                    'daily' => 'daily_challenge',
                    default => 'level',
                },
                'status' => 'started',
                'total_questions' => $questions->count(),
                'seconds_per_question' => $validated['mode'] === 'chrono' ? (int) $settings['chrono_seconds'] : null,
                'gameplay_config' => $settings,
                'started_at' => now(),
            ]);

            $session->questions()->attach($questions->values()->mapWithKeys(
                fn (Question $question, int $position): array => [$question->id => ['position' => $position + 1]],
            )->all());

            return $session;
        });

        return response()->json([
            'success' => true,
            'data' => [
                'session_id' => $session->id,
                'coins_balance' => (int) $request->user()->coins,
                'mode' => $validated['mode'],
                'seconds_per_question' => $validated['mode'] === 'chrono' ? (int) $settings['chrono_seconds'] : null,
                'helpers' => [
                    'hint' => ['available' => (bool) $settings['hint_enabled'], 'price' => (int) $settings['hint_cost']],
                    'skip' => ['available' => (bool) $settings['skip_enabled'], 'price' => (int) $settings['skip_cost']],
                    'pause_on_hint' => $validated['mode'] === 'chrono' && (bool) $settings['chrono_pause_on_hint'],
                    'pause_seconds' => $validated['mode'] === 'chrono' ? (int) $settings['chrono_hint_pause_seconds'] : 0,
                ],
                'questions' => $questions,
            ],
            'message' => $validated['mode'] === 'daily'
                ? 'Questions du jour récupérées.'
                : 'Questions récupérées avec succès.',
        ]);
    }

    /**
     * Lancement rapide hors ligne : toute la banque sans ville (texte seul : ni logos ni image, qui
     * demanderaient de garder les images sur le téléphone), plus le quiz du jour, au même format que
     * GET /quiz/questions. L'app tire ses 10 questions dedans, puis renvoie la partie par POST /sessions.
     */
    public function offlinePack(): JsonResponse
    {
        $with = 'answers:id,question_id,answer_text,is_correct,order';
        $bank = Question::query()->quickPlay()->where('is_active', true)->withoutLogos()
            ->where('type', 'text')->where(fn ($query) => $query->whereNull('image')->orWhere('image', ''))
            ->with($with)->orderBy('id')->get();
        // Même tirage que GET /quiz/questions?mode=daily : valable seulement pour la date indiquée.
        $daily = Question::query()->quickPlay()->where('is_active', true)->displayable()->withoutLogos()
            ->with($with)->orderBy('id')->get()->shuffle((int) now()->format('Ymd'))->take(10)->values();
        $settings = GameplaySetting::snapshot();

        return response()->json([
            'success' => true,
            'data' => [
                'generated_at' => now()->toISOString(),
                'chrono_seconds' => (int) $settings['chrono_seconds'],
                'questions' => $this->present($bank),
                'daily' => ['date' => now()->toDateString(), 'questions' => $this->present($daily)],
            ],
            'message' => 'Questions téléchargées pour le jeu hors ligne.',
        ]);
    }

    /** Format lu par l'app : options mélangées avec la bonne réponse marquée. */
    private function present(Collection $questions): Collection
    {
        // Une image référencée mais absente du disque rendrait la question injouable.
        return $questions->filter(fn (Question $question): bool => $question->isDisplayable())->values()
            ->map(function (Question $question): Question {
                $question->setAttribute('image_url', $question->imageUrl());
                $question->setAttribute('options', $question->answers->shuffle()->values()->map(
                    fn ($answer): array => [
                        'id' => $answer->id,
                        'option_text' => $answer->answer_text,
                        'is_correct' => (bool) $answer->is_correct,
                    ],
                ));

                return $question;
            });
    }
}
