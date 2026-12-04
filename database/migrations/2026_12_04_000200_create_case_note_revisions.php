<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Caso longitudinal, etapa 2: informações clínicas datadas, com autor e revisões.
// Uma correção cria uma nova linha (revision+1) apontando para a anterior; nada é regravado,
// para que uma análise futura possa referenciar a revisão exata que usou.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gv_case_note_revisions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('owner_id')->index();
            $t->foreignId('case_id')->constrained('gv_cases')->cascadeOnDelete();
            $t->char('note_key', 32);                          // identifica a nota ao longo das revisões
            $t->unsignedInteger('revision');                   // 1, 2, 3...
            $t->foreignId('previous_id')->nullable()->constrained('gv_case_note_revisions');
            $t->string('category', 24);
            $t->date('noted_on')->nullable();                  // data clínica da informação (opcional)
            $t->text('body');                                  // criptografado
            $t->string('author_name', 120);
            $t->unsignedBigInteger('author_id');
            $t->string('idempotency_key', 64)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['note_key', 'revision']);
            $t->unique(['case_id', 'idempotency_key']);
            $t->index(['case_id', 'note_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gv_case_note_revisions');
    }
};
