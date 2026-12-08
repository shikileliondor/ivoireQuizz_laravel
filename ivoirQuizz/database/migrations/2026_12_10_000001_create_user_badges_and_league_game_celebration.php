<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Félicitations de fin de partie : badges acquis (annoncés une seule fois, gardés même si leur
 * condition ne l'est plus) et félicitations d'une partie de Ligue, renvoyées telles quelles si
 * l'app rappelle /finish.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_badges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Identifiant de App\Services\Game\BadgeService::BADGES (first_quiz, streak_3…).
            $table->string('badge', 40);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['user_id', 'badge']);
        });

        Schema::table('weekly_league_games', function (Blueprint $table): void {
            $table->json('celebration')->nullable()->after('group_size');
        });
    }

    public function down(): void
    {
        Schema::table('weekly_league_games', function (Blueprint $table): void {
            $table->dropColumn('celebration');
        });
        Schema::dropIfExists('user_badges');
    }
};
