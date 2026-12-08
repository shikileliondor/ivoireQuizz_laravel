<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Amis et défis : réservés aux comptes sauvegardés. L'app propose alors la sauvegarde. */
class EnsureUserIsRegistered
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->is_guest) {
            return response()->json([
                'success' => false,
                'message' => 'Sauvegarde ton compte pour jouer avec tes amis.',
                'errors' => ['reason' => 'guest_account'],
            ], 403);
        }

        return $next($request);
    }
}
