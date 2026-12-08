<?php

namespace App\Http\Middleware;

use App\Models\GameplaySetting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Routes du mode Ligue : fermées si l'admin a désactivé la Ligue, et réservées aux comptes sauvegardés. */
class EnsureLeagueIsOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! GameplaySetting::section('league')['league_enabled']) {
            return $this->refuse('La Ligue n’est pas disponible pour le moment.', 'league_disabled');
        }
        if ($request->user()?->is_guest) {
            return $this->refuse('Sauvegarde ton compte pour jouer en Ligue.', 'guest_account');
        }

        return $next($request);
    }

    private function refuse(string $message, string $reason): Response
    {
        return response()->json(['success' => false, 'message' => $message, 'errors' => ['reason' => $reason]], 403);
    }
}
