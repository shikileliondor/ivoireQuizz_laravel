<?php

namespace App\Exceptions\Game;

use RuntimeException;

/** Refus métier du mode Ligue, rendu en { success: false, message, errors: { reason } }. */
class LeagueGameException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function alreadyAnswered(): self
    {
        return new self('Tu as déjà répondu à cette question.', 'already_answered', 409);
    }

    public static function gameFinished(): self
    {
        return new self('Cette partie est terminée.', 'game_finished', 409);
    }

    public static function noQuestions(): self
    {
        return new self('Aucune question disponible pour la Ligue.', 'no_questions', 422);
    }
}
