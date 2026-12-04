<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Fase 2 do experimento: caso com identidade própria e fases consolidadas.
// Uma fase registra as entradas escolhidas (com hash), a proposta integrada
// (GPT + GoIntelligence) e, ao ser selada, a memória do caso naquele ponto.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gv_cases', function (Blueprint $t) {
            $t->char('uid', 29)->nullable()->unique();
        });
        foreach (DB::table('gv_cases')->whereNull('uid')->pluck('id') as $id) {
            DB::table('gv_cases')->where('id', $id)->update(['uid' => 'cs_'.Str::lower((string) Str::ulid())]);
        }

        Schema::create('gv_case_phases', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('owner_id')->index();
            $t->foreignId('case_id')->constrained('gv_cases')->cascadeOnDelete();
            $t->unsignedInteger('number');
            $t->string('title', 120);
            // draft → consolidating → searching → ready → sealed; failed em qualquer etapa (retomável).
            $t->string('status', 16)->default('draft');
            $t->string('failed_stage', 16)->nullable();
            $t->text('question')->nullable();             // criptografada
            $t->longText('inputs');                        // seleção + conteúdo clínico canônico (criptografado)
            $t->char('input_hash', 64);
            $t->foreignId('previous_phase_id')->nullable()->constrained('gv_case_phases')->nullOnDelete();
            $t->longText('memory_before')->nullable();     // criptografada
            $t->longText('proposal')->nullable();          // saída integrada validada (criptografada)
            $t->longText('evidence')->nullable();          // plano com fontes do GoIntelligence (criptografado)
            $t->string('evidence_status', 24)->nullable();
            $t->longText('memory_after')->nullable();      // memória selada (criptografada)
            $t->json('provenance')->nullable();
            $t->string('idempotency_key', 64)->nullable();
            $t->string('author_name', 120);
            $t->unsignedBigInteger('author_id');
            $t->timestamp('sealed_at')->nullable();
            $t->string('sealed_by_name', 120)->nullable();
            $t->timestamps();
            $t->unique(['case_id', 'number']);
            $t->unique(['case_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gv_case_phases');
        Schema::table('gv_cases', function (Blueprint $t) {
            $t->dropUnique(['uid']);
            $t->dropColumn('uid');
        });
    }
};
