<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * users.games_played compte désormais toutes les parties terminées, Ligue comprise (PlayerStatsService).
 * Recalcul complet plutôt qu'un ajout : relancer ne compte rien deux fois, et une partie de Ligue
 * terminée entre la mise en ligne du code et cette migration n'est pas comptée en double.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->update(['games_played' => DB::raw(
            "(SELECT COUNT(*) FROM game_sessions WHERE game_sessions.user_id = users.id AND game_sessions.status IN ('completed', 'failed'))"
            ." + (SELECT COUNT(*) FROM weekly_league_games WHERE weekly_league_games.user_id = users.id AND weekly_league_games.status = 'finished'"
            .' AND EXISTS (SELECT 1 FROM weekly_league_answers WHERE weekly_league_answers.game_id = weekly_league_games.id AND weekly_league_answers.answered_at IS NOT NULL))'
        )]);
    }

    public function down(): void
    {
        // Rien à défaire : le compteur garde la même définition.
    }
};
