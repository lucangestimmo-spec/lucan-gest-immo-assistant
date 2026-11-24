<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tout document ou photo envoyé au bot est téléchargé (getFile) et conservé ici.
        Schema::create('telegram_files', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inbox_message_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('telegram_message_id')->nullable()->index();
            // Message « 📎 Fichier reçu » du bot : y répondre désigne aussi ce fichier.
            $t->unsignedBigInteger('notice_message_id')->nullable()->index();
            $t->string('kind');                    // document, photo
            $t->string('file_id', 500);
            $t->string('file_unique_id')->nullable();
            $t->string('file_name');
            $t->string('mime_type')->nullable();
            $t->unsignedBigInteger('size')->nullable();
            $t->string('path')->nullable();        // disque « local »
            $t->string('status')->default('en_attente'); // en_attente, telecharge, erreur
            $t->text('error')->nullable();
            // Mail auquel le fichier a été joint (un fichier n'est candidat qu'une fois).
            $t->foreignId('mail_message_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });

        Schema::table('mail_messages', function (Blueprint $t) {
            $t->json('attachment_ids')->nullable()->after('task_ids');
            // Préparation d'un nouveau mail : destinataire cherché, choix en attente, mention d'une PJ.
            $t->json('compose')->nullable()->after('attachment_ids');
        });
    }

    public function down(): void
    {
        Schema::table('mail_messages', function (Blueprint $t) {
            $t->dropColumn(['attachment_ids', 'compose']);
        });
        Schema::dropIfExists('telegram_files');
    }
};
