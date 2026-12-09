<?php

use App\Models\Collectible;
use App\Support\CollectionCards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Collection en trois albums de 10 cartes : le type d'une carte devient une chaîne (album tradition en plus de
 * personality et monument), et chaque réponse de Ligue garde la carte de catégorie qu'elle a fait avancer et le
 * compte atteint (récapitulatif de fin). Crée les 20 nouvelles cartes (database/data/collection_cards.php) sur une
 * installation qui a déjà ses cartes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collectibles', function (Blueprint $table): void {
            $table->string('type', 32)->change();
        });

        Schema::table('weekly_league_answers', function (Blueprint $table): void {
            $table->foreignId('collectible_id')->nullable()->constrained('collectibles')->nullOnDelete();
            $table->unsignedSmallInteger('card_progress')->nullable();
        });

        // Installation en service : ses cartes y sont, on ajoute les nouvelles. Base neuve : GameWorldSeeder les crée.
        if (Collectible::withTrashed()->exists()) {
            CollectionCards::apply();
        }
    }

    /** Le type reste une chaîne : le remettre en enum refuserait les cartes de l'album tradition. */
    public function down(): void
    {
        Schema::table('weekly_league_answers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('collectible_id');
            $table->dropColumn('card_progress');
        });
    }
};
