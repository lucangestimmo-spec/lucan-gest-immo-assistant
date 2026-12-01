<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Veille Rachat d'entreprise (docs/briefs/brief-agent-veille-rachat-entreprise.md, étape 2).
     * Une cible par SIREN, ou par annonce pour une annonce anonyme ; chaque publication
     * (BODACC, offre de reprise, annonce reçue par mail) est un signal, enregistré une seule fois.
     */
    public function up(): void
    {
        Schema::create('acquisition_targets', function (Blueprint $t) {
            $t->id();
            $t->string('siren', 9)->nullable()->unique();
            // Annonce sans SIREN : « source|référence » ou « source|URL ».
            $t->string('listing_key')->nullable()->unique();
            $t->string('name');
            $t->string('type'); // difficulte, a_vendre, hors_marche
            $t->string('source'); // bodacc, aj_mj, annonce, api_entreprises
            $t->string('sector')->nullable(); // agroalimentaire, loisirs, autre
            $t->string('naf', 6)->nullable();
            $t->string('department', 3)->nullable();
            $t->string('zone')->nullable(); // prioritaire, secondaire, hors_zone
            $t->text('url')->nullable();
            $t->json('details')->nullable();
            $t->string('status')->default('nouveau'); // nouveau, a_etudier, suivi, ecarte, offre_deposee
            $t->timestamps();
        });

        Schema::create('acquisition_signals', function (Blueprint $t) {
            $t->id();
            $t->string('source'); // bodacc, aspaj, mail
            $t->string('external_id');
            $t->foreignId('acquisition_target_id')->nullable()->constrained()->nullOnDelete();
            $t->string('siren', 9)->nullable()->index();
            $t->string('kind'); // procedure, vente, depot_comptes, modification, offre_reprise, annonce, alerte_mail
            $t->text('title');
            $t->text('url')->nullable();
            $t->dateTime('published_at')->nullable();
            $t->boolean('watched')->default(false);
            $t->json('details')->nullable();
            $t->timestamps();
            $t->unique(['source', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acquisition_signals');
        Schema::dropIfExists('acquisition_targets');
    }
};
