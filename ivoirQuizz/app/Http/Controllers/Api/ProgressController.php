<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Friendship;
use App\Models\GameSession;
use App\Services\Game\BadgeService;
use App\Services\Game\PlayerStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProgressController extends Controller
{
    public function achievements(Request $request, BadgeService $badgeService, PlayerStatsService $stats): JsonResponse
    {
        $user = $request->user();
        $sessions = GameSession::where('user_id', $user->id)->whereNotNull('completed_at');
        $badges = $badgeService->list($user);
        // Même semaine que le classement hebdomadaire ; toutes les parties terminées comptent, Ligue comprise.
        [$weekStart, $nextWeek] = $stats->currentWeek();

        return response()->json(['success' => true, 'data' => [
            'badges' => $badges,
            'objectives' => [
                ['id' => 'daily_quiz', 'name' => 'Jouer au quiz du jour', 'progress' => (clone $sessions)->whereDate('completed_at', today())->where('mode', 'daily_challenge')->count(), 'target' => 1],
                ['id' => 'weekly_games', 'name' => 'Terminer 5 parties', 'progress' => $stats->gamesBetween($user, $weekStart, $nextWeek), 'target' => 5],
                ['id' => 'friend_challenge', 'name' => 'Terminer un défi entre amis', 'progress' => DB::table('friend_challenges')->where('status', 'completed')->where(fn ($q) => $q->where('challenger_id', $user->id)->orWhere('opponent_id', $user->id))->count(), 'target' => 1],
            ],
        ]]);
    }

    public function invite(Request $request): JsonResponse
    {
        $code = $request->user()->friend_code;
        return response()->json(['success' => true, 'data' => [
            'friend_code' => $code,
            'message' => "Rejoins-moi sur IvoireQuiz ! Ajoute-moi avec mon code ami : {$code}",
        ]]);
    }
}
