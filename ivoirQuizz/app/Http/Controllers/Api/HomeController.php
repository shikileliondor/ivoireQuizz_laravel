<?php

namespace App\Http\Controllers\Api;

use App\Enums\GameConstants;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\GameSession;
use App\Services\Game\PlayerStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    /**
     * Return all home screen data in a single payload.
     */
    public function index(Request $request, PlayerStatsService $stats): JsonResponse
    {
        $user = $request->user();

        $categories = Category::where('is_active', true)
            ->withCount(['questions' => function ($q) {
                $q->where('is_active', true);
            }])
            ->get();

        // Un défi entre amis n'est pas une partie à reprendre : l'app ne connaît pas ce mode.
        $lastSession = GameSession::where('user_id', $user->id)
            ->where('mode', '!=', GameConstants::MODE_FRIEND_CHALLENGE)
            ->with('category:id,name')
            ->latest()
            ->first();

        return response()->json([
            'success' => true,
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'pseudo' => $user->pseudo,
                    'email' => $user->email,
                    'friend_code' => $user->friend_code,
                    'avatar_id' => $user->avatar_id,
                    // Score du classement général, comme partout ailleurs.
                    'total_score' => $stats->totals([(int) $user->id])[(int) $user->id],
                    'games_played' => $user->games_played,
                ],
                'categories' => $categories,
                'last_session' => $lastSession,
            ],
        ]);
    }
}
