<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Filet de sécurité : tout ce que tu envoies est stocké brut avant traitement.
        Schema::create('inbox_messages', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('telegram_message_id')->nullable();
            $t->string('type')->default('text'); // text, photo, document, voice, other
            $t->longText('content')->nullable();
            $t->json('raw')->nullable();
            $t->string('routed_to')->nullable();
            $t->longText('reply')->nullable();
            $t->timestamp('processed_at')->nullable();
            $t->text('error')->nullable();
            $t->timestamps();
        });

        Schema::create('dossiers', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('type')->nullable(); // operation_immo, saas, partenariat, autre
            $t->string('status')->default('actif');
            $t->string('crm_ref')->nullable();
            $t->longText('notes')->nullable();
            $t->timestamps();
        });

        Schema::create('assets', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('type'); // outil, donnees, app, reseau, bien, structure, activite
            $t->text('description')->nullable();
            $t->string('origin_project')->nullable();
            $t->timestamps();
        });

        Schema::create('ideas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inbox_message_id')->nullable()->constrained()->nullOnDelete();
            $t->text('content');
            $t->string('title')->nullable();
            $t->string('linked_project')->nullable();
            $t->json('reusable_assets')->nullable();
            $t->text('synergies')->nullable();
            $t->text('dispersion_risk')->nullable();
            $t->text('next_action')->nullable();
            $t->unsignedTinyInteger('score')->nullable();
            $t->text('verdict')->nullable();
            $t->string('status')->default('nouvelle'); // nouvelle, a_creuser, validee, archivee
            $t->timestamp('evaluated_at')->nullable();
            $t->timestamps();
        });

        Schema::create('strategy_versions', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('version')->nullable();
            $t->longText('content');
            $t->string('status')->default('proposed'); // proposed, active, rejected, superseded
            $t->text('reason')->nullable();
            $t->foreignId('idea_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('validated_at')->nullable();
            $t->timestamps();
        });

        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->text('notes')->nullable();
            $t->foreignId('dossier_id')->nullable()->constrained()->nullOnDelete();
            $t->dateTime('due_at')->nullable();
            $t->boolean('has_time')->default(false);
            $t->dateTime('remind_at')->nullable();
            $t->string('status')->default('ouverte'); // ouverte, bloquee, faite, abandonnee
            $t->string('relance_step')->nullable();
            $t->dateTime('ladder_start_at')->nullable();
            $t->unsignedInteger('relance_count')->default(0);
            $t->unsignedInteger('postpone_count')->default(0);
            $t->dateTime('last_relance_at')->nullable();
            $t->text('abandon_reason')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->timestamps();

            $t->index(['status', 'due_at']);
        });

        Schema::create('task_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('task_id')->constrained()->cascadeOnDelete();
            $t->string('type'); // creee, relance, faite, reportee, abandonnee, bloquee, rappel
            $t->json('payload')->nullable();
            $t->timestamps();
        });

        Schema::create('settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->json('value')->nullable();
            $t->timestamps();
        });

        Schema::create('agent_runs', function (Blueprint $t) {
            $t->id();
            $t->string('agent');
            $t->string('model');
            $t->json('input')->nullable();
            $t->json('output')->nullable();
            $t->unsignedInteger('input_tokens')->nullable();
            $t->unsignedInteger('output_tokens')->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->text('error')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['agent_runs', 'settings', 'task_events', 'tasks', 'strategy_versions', 'ideas', 'assets', 'dossiers', 'inbox_messages'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
