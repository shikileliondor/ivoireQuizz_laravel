<?php

namespace App\Http\Requests\Api\V1\Game;

use App\Http\Requests\Api\V1\ApiRequest;

/** Partie de campagne jouée hors ligne, renvoyée au retour du réseau. */
class SyncOfflineGameRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'client_id' => ['required', 'uuid'],
            'level_id' => ['required', 'integer', 'exists:levels,id'],
            'mode' => ['sometimes', 'in:level,chrono'],
            // Fin de la partie sur le téléphone : au plus 7 jours, et pas dans le futur (5 min de marge d'horloge).
            'played_at' => ['required', 'date', 'after_or_equal:'.now()->subDays(7)->toIso8601String(), 'before_or_equal:'.now()->addMinutes(5)->toIso8601String()],
            'answers' => ['required', 'array', 'min:1', 'max:50'],
            'answers.*.question_id' => ['required', 'integer', 'distinct'],
            'answers.*.answer_id' => ['nullable', 'integer'],
            'answers.*.response_time' => ['required', 'integer', 'min:0', 'max:300'],
            'score' => ['prohibited'],
            'coins' => ['prohibited'],
            'xp' => ['prohibited'],
        ];
    }
}
