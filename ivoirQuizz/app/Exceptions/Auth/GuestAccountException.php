<?php

namespace App\Exceptions\Auth;

use RuntimeException;

/** Sauvegarde d'un compte invité refusée : reason = already_saved ou account_exists. */
class GuestAccountException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function alreadySaved(): self
    {
        return new self('already_saved', 'Ce compte est déjà sauvegardé.');
    }

    public static function accountExists(): self
    {
        return new self('account_exists', 'Un compte existe déjà avec cette adresse : connecte-toi.');
    }
}
