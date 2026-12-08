<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Mot de passe des joueurs : 6 caractères minimum, sans obligation de lettres et de chiffres, saisi une
 * seule fois. La confirmation n'est vérifiée que si l'app l'envoie encore (anciennes versions).
 */
final class PasswordRule
{
    public const MIN = 6;

    public static function rules(Request $request): array
    {
        return ['required', 'string', 'min:'.self::MIN, 'max:255', Rule::when($request->filled('password_confirmation'), 'confirmed')];
    }
}
