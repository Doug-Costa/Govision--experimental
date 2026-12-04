<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Snapshots imutáveis de cada revisão concluída (auditoria G22).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gv_analysis_runs', function (Blueprint $t) {
            $t->json('snapshots')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gv_analysis_runs', function (Blueprint $t) {
            $t->dropColumn('snapshots');
        });
    }
};
