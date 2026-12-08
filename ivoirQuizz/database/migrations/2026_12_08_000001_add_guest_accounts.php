<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mode invité : on joue d'abord, on sauvegarde son compte ensuite. Un invité n'a ni e-mail ni mot de passe
 * jusqu'à la sauvegarde, qui transforme le même compte en compte normal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('email', 191)->nullable()->change();
            $table->boolean('is_guest')->default(false)->index()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['is_guest']);
            $table->dropColumn('is_guest');
        });
    }
};
