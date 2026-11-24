<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_messages', function (Blueprint $t) {
            $t->id();
            $t->string('message_id', 500)->unique();
            $t->string('box');                 // boîte d'où l'on répondra
            $t->json('seen_in')->nullable();   // toutes les boîtes où il a été vu
            $t->unsignedBigInteger('uid')->nullable();
            $t->string('gm_thread_id')->nullable();
            $t->string('from_email')->nullable();
            $t->string('from_name')->nullable();
            $t->string('reply_to')->nullable();
            $t->json('to')->nullable();
            $t->json('cc')->nullable();
            $t->string('subject', 1000)->nullable();
            $t->dateTime('received_at')->nullable();
            $t->longText('body_text')->nullable();
            $t->text('references')->nullable();
            $t->json('labels')->nullable();
            // Analyse
            $t->string('category')->nullable();
            $t->boolean('urgent')->default(false);
            $t->boolean('needs_reply')->default(false);
            $t->string('reply_channel')->nullable(); // email, texte_a_copier, aucun
            $t->text('summary')->nullable();
            $t->foreignId('dossier_id')->nullable()->constrained()->nullOnDelete();
            $t->json('task_ids')->nullable();
            // nouveau, analyse, silencieux, propose, envoye, repondu_main, ignore, erreur
            $t->string('status')->default('nouveau');
            $t->text('error')->nullable();
            $t->timestamps();

            $t->index(['status', 'box']);
        });

        Schema::create('mail_drafts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('mail_message_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->string('to_email');
            $t->string('subject', 1000);
            $t->longText('body');               // sans la signature
            $t->text('instruction')->nullable(); // correction demandée par Guillaume
            $t->string('status')->default('proposed'); // proposed, superseded, sending, sent, cancelled, failed
            $t->dateTime('sent_at')->nullable();
            $t->text('error')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_drafts');
        Schema::dropIfExists('mail_messages');
    }
};
