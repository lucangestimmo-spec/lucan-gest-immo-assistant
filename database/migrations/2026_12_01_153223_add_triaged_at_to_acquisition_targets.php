<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Veille Rachat : le tri (filtre et petit modèle) passe avant la recherche du site, la fouille et la fiche. */
    public function up(): void
    {
        Schema::table('acquisition_targets', function (Blueprint $t) {
            $t->dateTime('triaged_at')->nullable()->after('enriched_at');
        });
    }

    public function down(): void
    {
        Schema::table('acquisition_targets', function (Blueprint $t) {
            $t->dropColumn('triaged_at');
        });
    }
};
