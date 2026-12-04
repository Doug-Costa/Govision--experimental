<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Experimento, fase 4: volumes 3D do caso (CBCT/TC) e tarefas executadas no 3D Slicer.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gv_volumes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('owner_id')->index();
            $t->foreignId('case_id')->constrained('gv_cases')->cascadeOnDelete();
            $t->string('title', 120);
            $t->date('acquired_on')->nullable();
            $t->string('format', 12); // nrrd | nifti | dicom_zip
            $t->char('sha256', 64);
            $t->unsignedBigInteger('bytes');
            $t->string('status', 12)->default('pending'); // pending | ready | failed
            $t->text('geometry')->nullable(); // criptografado
            $t->string('error', 300)->nullable();
            $t->string('idempotency_key', 80)->nullable();
            $t->timestamps();
            $t->unique(['case_id', 'idempotency_key']);
        });

        Schema::create('gv_slicer_jobs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('owner_id')->index();
            $t->foreignId('case_id')->constrained('gv_cases')->cascadeOnDelete();
            $t->foreignId('volume_id')->constrained('gv_volumes')->cascadeOnDelete();
            $t->string('kind', 32);
            $t->json('params');
            $t->string('status', 12)->default('queued'); // queued | running | succeeded | failed
            $t->string('remote_id', 32)->nullable();
            $t->text('result')->nullable(); // criptografado
            $t->json('files')->nullable();
            $t->string('error', 300)->nullable();
            $t->string('author_name', 120)->nullable();
            $t->unsignedBigInteger('author_id')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gv_slicer_jobs');
        Schema::dropIfExists('gv_volumes');
    }
};
