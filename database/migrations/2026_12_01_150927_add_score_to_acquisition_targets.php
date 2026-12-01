<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Veille Rachat, étape 4 : note sur 100 (la fiche complète est dans details.fiche). */
    public function up(): void
    {
        Schema::table('acquisition_targets', function (Blueprint $t) {
            $t->unsignedTinyInteger('score')->nullable()->after('status');
            $t->dateTime('scored_at')->nullable()->after('dug_at');
        });
    }

    public function down(): void
    {
        Schema::table('acquisition_targets', function (Blueprint $t) {
            $t->dropColumn(['score', 'scored_at']);
        });
    }
};
