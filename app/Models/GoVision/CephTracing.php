<?php

namespace App\Models\GoVision;

use Illuminate\Database\Eloquent\Model;

// Uma versão do traçado cefalométrico de um exame. Gravar cria versão nova; as antigas ficam.
class CephTracing extends Model
{
    protected $table = 'gv_ceph_tracings';

    protected $fillable = ['owner_id', 'case_id', 'exam_id', 'version', 'analysis', 'points', 'measures', 'calibration', 'author_name', 'author_id'];

    protected function casts(): array
    {
        return ['points' => 'encrypted:array', 'measures' => 'array'];
    }

    public static function latestFor(int $examId): ?self
    {
        return self::where('exam_id', $examId)->orderByDesc('version')->first();
    }
}
