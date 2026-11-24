<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_messages', function (Blueprint $t) {
            // entrant : mail reçu auquel on répond ; sortant : nouveau mail demandé par Guillaume
            $t->string('direction')->default('entrant')->after('id');
        });
    }

    public function down(): void
    {
        Schema::table('mail_messages', function (Blueprint $t) {
            $t->dropColumn('direction');
        });
    }
};
