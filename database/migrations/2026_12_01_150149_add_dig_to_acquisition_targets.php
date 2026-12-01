<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Veille Rachat, étape 3 bis : fourchette d'EBE issue d'une fouille (jamais un chiffre unique). */
    public function up(): void
    {
        Schema::table('acquisition_targets', function (Blueprint $t) {
            $t->bigInteger('ebe_low')->nullable()->after('ebe');
            $t->bigInteger('ebe_high')->nullable()->after('ebe_low');
            $t->dateTime('dug_at')->nullable()->after('enriched_at');
        });
    }

    public function down(): void
    {
        Schema::table('acquisition_targets', function (Blueprint $t) {
            $t->dropColumn(['ebe_low', 'ebe_high', 'dug_at']);
        });
    }
};
