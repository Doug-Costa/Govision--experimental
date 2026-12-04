<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Experimento: traçados cefalométricos versionados (pontos marcados pelo profissional).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gv_ceph_tracings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('owner_id')->index();
            $t->foreignId('case_id')->constrained('gv_cases')->cascadeOnDelete();
            $t->foreignId('exam_id')->constrained('gv_exams')->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->string('analysis', 32);
            $t->text('points'); // criptografado
            $t->json('measures');
            $t->string('calibration', 24)->default('none');
            $t->string('author_name', 120)->nullable();
            $t->unsignedBigInteger('author_id')->nullable();
            $t->timestamps();
            $t->unique(['exam_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gv_ceph_tracings');
    }
};
