<?php

namespace App\Models\GoVision;

use Illuminate\Database\Eloquent\Model;

// Versão das marcações de um exame. Cada gravação cria uma versão nova; as antigas ficam.
class ExamMark extends Model
{
    protected $table = 'gv_exam_marks';

    protected $fillable = ['owner_id', 'exam_id', 'version', 'payload', 'count', 'author_name', 'author_id'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array'];
    }
}
