<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Fase 3 do experimento: exames DICOM (original no Orthanc + arquivo local, exibição PNG)
// e marcações versionadas do visualizador, em coordenadas de pixel da imagem.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gv_exams', function (Blueprint $t) {
            $t->string('source_format', 8)->default('image');
            $t->text('dicom')->nullable(); // JSON criptografado, só metadados técnicos
            $t->string('orthanc_id', 64)->nullable();
            $t->char('source_sha256', 64)->nullable();
        });

        Schema::create('gv_exam_marks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('owner_id')->index();
            $t->foreignId('exam_id')->constrained('gv_exams')->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->text('payload'); // criptografado
            $t->unsignedInteger('count')->default(0);
            $t->string('author_name', 120)->nullable();
            $t->unsignedBigInteger('author_id')->nullable();
            $t->timestamps();
            $t->unique(['exam_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gv_exam_marks');
        Schema::table('gv_exams', function (Blueprint $t) {
            $t->dropColumn(['source_format', 'dicom', 'orthanc_id', 'source_sha256']);
        });
    }
};
