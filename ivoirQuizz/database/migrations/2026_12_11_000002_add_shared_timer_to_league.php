<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chrono partagé en Ligue : un seul chrono pour la partie, rallongé à chaque bonne réponse.
 * Une saison ouverte avant cette migration (timer null) et ses parties gardent un chrono par question.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weekly_league_seasons', function (Blueprint $table): void {
            $table->string('timer', 12)->nullable()->after('status');
        });

        Schema::table('weekly_league_games', function (Blueprint $table): void {
            $table->string('timer', 12)->default('per_question')->after('status');
            $table->unsignedInteger('bonus_ms')->nullable()->after('speed_bonus_max');
            $table->unsignedSmallInteger('points_per_second')->nullable()->after('bonus_ms');
            $table->unsignedInteger('remaining_ms')->nullable()->after('clock_ms');
            $table->dateTime('ready_at')->nullable()->after('remaining_ms');
            $table->unsignedInteger('time_bonus_points')->nullable()->after('league_points');
        });

        Schema::table('weekly_league_answers', function (Blueprint $table): void {
            $table->unsignedInteger('charged_ms')->nullable()->after('server_elapsed_ms');
            $table->unsignedInteger('remaining_ms')->nullable()->after('charged_ms');
        });
    }

    public function down(): void
    {
        Schema::table('weekly_league_answers', function (Blueprint $table): void {
            $table->dropColumn(['charged_ms', 'remaining_ms']);
        });
        Schema::table('weekly_league_games', function (Blueprint $table): void {
            $table->dropColumn(['timer', 'bonus_ms', 'points_per_second', 'remaining_ms', 'ready_at', 'time_bonus_points']);
        });
        Schema::table('weekly_league_seasons', function (Blueprint $table): void {
            $table->dropColumn('timer');
        });
    }
};
