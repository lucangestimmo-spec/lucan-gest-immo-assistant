<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Instantanés poussés par le Mac pour le brief du matin (docs/briefs/reponse.md §5), purgés à 14 jours. */
    public function up(): void
    {
        Schema::create('mac_snapshots', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('version');
            $t->dateTime('generated_at');
            $t->dateTime('received_at')->index();
            $t->json('payload');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mac_snapshots');
    }
};
