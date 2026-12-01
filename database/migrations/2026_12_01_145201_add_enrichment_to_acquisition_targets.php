<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Veille Rachat, étape 3 : derniers comptes connus et site internet de chaque cible. */
    public function up(): void
    {
        Schema::table('acquisition_targets', function (Blueprint $t) {
            $t->bigInteger('revenue')->nullable()->after('zone');
            $t->bigInteger('ebe')->nullable()->after('revenue');
            $t->string('ebe_source')->nullable()->after('ebe'); // comptes_publies, annonce, fouille, inconnu
            $t->string('accounts_year', 4)->nullable()->after('ebe_source');
            $t->text('website')->nullable()->after('url');
            $t->dateTime('enriched_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('acquisition_targets', function (Blueprint $t) {
            $t->dropColumn(['revenue', 'ebe', 'ebe_source', 'accounts_year', 'website', 'enriched_at']);
        });
    }
};
