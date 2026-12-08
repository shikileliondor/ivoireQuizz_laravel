<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mode Ligue : saisons d'une semaine, groupes de joueurs d'une même division, parties chronométrées
 * vérifiées par le serveur. Tables à part : leagues / league_seasons / league_members restent celles
 * de l'XP de Campagne (GET /v1/league/current et /v1/league/ranking), inchangées.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weekly_league_seasons', function (Blueprint $table): void {
            $table->id();
            // Lundi de la semaine (2026-12-07), suivi de #2, #3… si l'admin clôture avant la fin.
            $table->string('key', 20)->unique();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status', 10)->default('active');
            $table->dateTime('closed_at')->nullable();
            $table->string('closed_by', 10)->nullable();
            $table->timestamps();

            $table->index(['status', 'ends_at']);
        });

        Schema::create('weekly_league_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('season_id')->constrained('weekly_league_seasons')->cascadeOnDelete();
            $table->string('division', 10);
            // Places du groupe, fixées à sa création.
            $table->unsignedSmallInteger('size');
            $table->timestamps();

            $table->index(['season_id', 'division']);
        });

        Schema::create('weekly_league_players', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('season_id')->constrained('weekly_league_seasons')->cascadeOnDelete();
            $table->foreignId('group_id')->constrained('weekly_league_groups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('division', 10);
            $table->unsignedInteger('points')->default(0);
            // Départage des égalités : le premier arrivé à ce total passe devant.
            $table->dateTime('points_reached_at');
            // Résultat, écrit à la clôture de la saison.
            $table->unsignedSmallInteger('final_rank')->nullable();
            $table->string('outcome', 10)->nullable();
            $table->string('to_division', 10)->nullable();
            $table->timestamps();

            $table->unique(['season_id', 'user_id']);
            $table->index(['group_id', 'points']);
            $table->index(['user_id', 'outcome']);
        });

        Schema::create('weekly_league_games', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('season_id')->constrained('weekly_league_seasons')->cascadeOnDelete();
            $table->foreignId('player_id')->constrained('weekly_league_players')->cascadeOnDelete();
            $table->string('status', 10)->default('started');
            // Règles figées au départ de la partie.
            $table->unsignedTinyInteger('seconds_per_question');
            $table->unsignedSmallInteger('points_per_correct');
            $table->unsignedSmallInteger('speed_bonus_max');
            // Horloge serveur (ms) : départ de la partie, puis dernière réponse reçue.
            $table->unsignedBigInteger('clock_ms');
            $table->unsignedTinyInteger('total_questions');
            $table->unsignedTinyInteger('correct_answers')->nullable();
            $table->unsignedInteger('league_points')->nullable();
            $table->unsignedInteger('total_points')->nullable();
            $table->unsignedSmallInteger('rank_before')->nullable();
            $table->unsignedSmallInteger('rank_after')->nullable();
            $table->unsignedSmallInteger('group_size')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['season_id', 'status']);
        });

        Schema::create('weekly_league_answers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('game_id')->constrained('weekly_league_games')->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->unsignedBigInteger('option_id')->nullable();
            $table->boolean('is_correct')->nullable();
            $table->unsignedInteger('time_ms')->nullable();
            $table->unsignedInteger('server_elapsed_ms')->nullable();
            $table->unsignedSmallInteger('points')->default(0);
            $table->dateTime('answered_at')->nullable();
            $table->timestamps();

            $table->unique(['game_id', 'question_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_league_answers');
        Schema::dropIfExists('weekly_league_games');
        Schema::dropIfExists('weekly_league_players');
        Schema::dropIfExists('weekly_league_groups');
        Schema::dropIfExists('weekly_league_seasons');
    }
};
