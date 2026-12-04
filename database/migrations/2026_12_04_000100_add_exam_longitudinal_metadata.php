<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Caso longitudinal, etapa 1: cada arquivo do caso tem modalidade, data de aquisição
// (opcional, separada da data de envio = created_at), região/dentes FDI, lado e vista.
// Exames existentes passam a ser "panoramic" sem data de aquisição; nada é regravado.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gv_exams', function (Blueprint $t) {
            $t->string('modality', 24)->default('panoramic')->after('case_id');
            $t->date('acquired_on')->nullable()->after('modality');
            $t->string('region', 40)->nullable()->after('acquired_on');
            $t->string('laterality', 12)->nullable()->after('region');
            $t->string('view', 24)->nullable()->after('laterality');
            $t->text('description')->nullable()->after('view');
            $t->index(['case_id', 'modality']);
        });
    }

    public function down(): void
    {
        Schema::table('gv_exams', function (Blueprint $t) {
            $t->dropIndex(['case_id', 'modality']);
            $t->dropColumn(['modality', 'acquired_on', 'region', 'laterality', 'view', 'description']);
        });
    }
};
