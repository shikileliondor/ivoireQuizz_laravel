<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indices en Ligue (chrono partagé) : prix et pause copiés sur la partie à son démarrage,
 * indice acheté noté sur la question de la partie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weekly_league_games', function (Blueprint $table): void {
            // null : pas d'indice dans cette partie (désactivé ou chrono par question).
            $table->unsignedInteger('hint_cost')->nullable()->after('points_per_second');
            $table->unsignedInteger('hint_pause_ms')->nullable()->after('hint_cost');
        });

        Schema::table('weekly_league_answers', function (Blueprint $table): void {
            $table->unsignedInteger('hint_cost')->nullable()->after('remaining_ms');
            $table->unsignedInteger('hint_pause_ms')->nullable()->after('hint_cost');
            $table->dateTime('hint_at')->nullable()->after('hint_pause_ms');
        });
    }

    public function down(): void
    {
        Schema::table('weekly_league_answers', function (Blueprint $table): void {
            $table->dropColumn(['hint_cost', 'hint_pause_ms', 'hint_at']);
        });
        Schema::table('weekly_league_games', function (Blueprint $table): void {
            $table->dropColumn(['hint_cost', 'hint_pause_ms']);
        });
    }
};
