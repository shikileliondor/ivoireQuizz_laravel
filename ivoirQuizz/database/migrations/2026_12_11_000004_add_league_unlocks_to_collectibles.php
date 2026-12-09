<?php

use App\Models\WeeklyLeaguePlayer;
use App\Services\Game\CollectionService;
use App\Support\CollectionCards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Collection gagnée en Ligue : « Le savais-tu ? » et règle de déblocage de chaque carte. Pose les textes et les
 * règles des cartes existantes (database/data/collection_cards.php), puis donne les cartes de division et de
 * 1er de groupe déjà méritées lors des saisons closes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collectibles', function (Blueprint $table): void {
            $table->text('fun_fact')->nullable()->after('description');
            $table->string('unlock_rule', 32)->nullable()->after('is_active');
            $table->string('unlock_division', 12)->nullable()->after('unlock_rule');
            $table->foreignId('unlock_category_id')->nullable()->after('unlock_division')->constrained('categories')->nullOnDelete();
            $table->unsignedSmallInteger('unlock_target')->nullable()->after('unlock_category_id');
        });

        // Cartes déjà en base seulement : les nouvelles cartes (dont l'album tradition) arrivent en 000005.
        CollectionCards::apply(create: false);

        $collection = app(CollectionService::class);
        WeeklyLeaguePlayer::query()->whereNotNull('outcome')->lazyById()
            ->each(fn (WeeklyLeaguePlayer $player) => $collection->grantSeasonResult($player));
    }

    public function down(): void
    {
        Schema::table('collectibles', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('unlock_category_id');
            $table->dropColumn(['fun_fact', 'unlock_rule', 'unlock_division', 'unlock_target']);
        });
    }
};
