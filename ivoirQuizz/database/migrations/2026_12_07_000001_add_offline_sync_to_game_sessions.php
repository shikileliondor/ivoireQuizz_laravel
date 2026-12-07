<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parties jouées hors ligne : l'app leur donne un identifiant et les renvoie au retour du réseau.
 * L'index unique empêche qu'un renvoi après coupure soit compté (et payé) deux fois.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_sessions', function (Blueprint $table): void {
            $table->uuid('client_uuid')->nullable()->after('user_id');
            $table->boolean('played_offline')->default(false)->after('client_uuid');
            $table->unique(['user_id', 'client_uuid']);
        });
    }

    public function down(): void
    {
        Schema::table('game_sessions', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'client_uuid']);
            $table->dropColumn(['client_uuid', 'played_offline']);
        });
    }
};
