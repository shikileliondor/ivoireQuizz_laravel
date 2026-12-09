<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Game\PlayerStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    /**
     * Update authenticated user profile.
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'avatar_id' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $request->user()->update($validated);

        return response()->json([
            'success' => true,
            'data' => [
                'user' => $request->user()->fresh(),
            ],
            'message' => 'Profil mis à jour avec succès.',
        ]);
    }

    /**
     * Statistiques du profil, tous modes confondus (Ligue comprise) : mêmes parties que les badges et
     * les objectifs, même score total que le classement général (PlayerStatsService).
     */
    public function stats(Request $request, PlayerStatsService $stats): JsonResponse
    {
        $user = $request->user();
        $summary = $stats->summary($user);
        $successRate = $summary['total_questions'] > 0
            ? round($summary['correct_answers'] / $summary['total_questions'] * 100, 2)
            : 0;

        return response()->json([
            'success' => true,
            'data' => [
                'total_games_played' => $summary['games'],
                'best_score' => $summary['best_score'],
                'success_rate' => $successRate,
                'total_score' => $stats->totals([(int) $user->id])[(int) $user->id],
                'by_category' => $stats->byCategory($user),
            ],
            'message' => 'Statistiques du profil récupérées.',
        ]);
    }
}
