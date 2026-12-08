<?php

namespace App\Http\Requests\Api\V1\Game;

use App\Http\Requests\Api\V1\ApiRequest;

/** Réponse à une question de Ligue. option_id null : le temps est écoulé sans réponse. */
class AnswerLeagueQuestionRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'question_id' => ['required', 'integer'],
            'option_id' => ['nullable', 'integer'],
            'time_ms' => ['required', 'integer', 'min:0', 'max:3600000'],
        ];
    }
}
