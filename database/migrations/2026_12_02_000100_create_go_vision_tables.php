<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// patients -> cases -> exams -> analysis_runs. Dados de contato ficam
// criptografados (casts encrypted) e nunca saem para provedor, URL ou log.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gv_patients', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('owner_id')->index();
            $t->text('name');
            $t->text('phone')->nullable();
            $t->text('extra_contact')->nullable();
            $t->text('email')->nullable();
            $t->text('cpf')->nullable();
            $t->char('cpf_last4', 4)->nullable();
            // Nome criptografado: a busca é feita em memória sobre os pacientes do próprio dono.
            $t->timestamps();
        });

        Schema::create('gv_cases', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('owner_id')->index();
            $t->foreignId('patient_id')->constrained('gv_patients')->cascadeOnDelete();
            $t->string('title', 160);
            $t->text('clinical_question')->nullable();
            // draft | processing | in_review | reviewed
            $t->string('status', 24)->default('draft');
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('gv_exams', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('owner_id')->index();
            $t->foreignId('case_id')->constrained('gv_cases')->cascadeOnDelete();
            $t->char('sha256', 64);
            $t->string('mime', 32);
            $t->unsignedBigInteger('bytes');
            $t->unsignedInteger('width');
            $t->unsignedInteger('height');
            $t->boolean('is_sample')->default(false);
            $t->string('idempotency_key', 64)->nullable();
            $t->timestamps();
            $t->unique(['owner_id', 'case_id', 'idempotency_key']);
        });

        Schema::create('gv_analysis_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('exam_id')->constrained('gv_exams')->cascadeOnDelete();
            $t->unsignedBigInteger('owner_id')->index();
            $t->unsignedInteger('attempt')->default(1);
            // queued | visual_processing | annotation_review | evidence_search
            // | ready_for_review | input_rejected | retryable_error
            $t->string('status', 32)->default('queued');
            $t->string('failed_stage', 16)->nullable(); // visual | evidence
            $t->string('code', 40)->nullable();          // código semântico/erro exibido
            $t->json('visual')->nullable();              // JSON visual validado (rascunho do modelo)
            $t->json('visual_reviewed')->nullable();     // versão revisada pelo profissional
            $t->json('annotations')->nullable();
            $t->string('evidence_status', 24)->nullable(); // ok | partial | no_relevant_sources | unavailable
            $t->json('evidence')->nullable();
            $t->json('provenance')->nullable();          // driver, modelo, schema, tempos; nunca dados do paciente
            $t->unsignedInteger('review_version')->default(0);
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('gv_case_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('case_id')->constrained('gv_cases')->cascadeOnDelete();
            $t->string('kind', 40);
            $t->json('data')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gv_case_events');
        Schema::dropIfExists('gv_analysis_runs');
        Schema::dropIfExists('gv_exams');
        Schema::dropIfExists('gv_cases');
        Schema::dropIfExists('gv_patients');
    }
};
