<?php

namespace App\Models\GoVision;

use App\GoVision\Fdi;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Exam extends Model
{
    protected $table = 'gv_exams';

    protected $fillable = ['owner_id', 'case_id', 'modality', 'acquired_on', 'region', 'laterality', 'view', 'description',
        'sha256', 'mime', 'bytes', 'width', 'height', 'is_sample', 'idempotency_key',
        'source_format', 'dicom', 'orthanc_id', 'source_sha256'];

    // Caso longitudinal (04/12/2026). Só a panorâmica tem análise automatizada verificada;
    // as demais ficam com "Revisão manual disponível" até o adaptador ser habilitado.
    public const MODALITIES = [
        'panoramic' => 'Panorâmica',
        'periapical' => 'Periapical',
        'cephalometric' => 'Telerradiografia (cefalometria)',
        'intraoral_photo' => 'Fotografia intraoral',
        'extraoral_photo' => 'Fotografia extraoral',
        'other' => 'Imagem complementar',
    ];

    public const ANALYZABLE = ['panoramic'];

    public const LATERALITY = ['right' => 'Direito', 'left' => 'Esquerdo', 'bilateral' => 'Bilateral'];

    public const VIEWS = [
        'intraoral_photo' => ['frontal' => 'Frontal', 'occlusal_upper' => 'Oclusal superior', 'occlusal_lower' => 'Oclusal inferior',
            'lateral_right' => 'Lateral direita', 'lateral_left' => 'Lateral esquerda'],
        'extraoral_photo' => ['frontal' => 'Frontal', 'smile' => 'Sorriso', 'profile_right' => 'Perfil direito', 'profile_left' => 'Perfil esquerdo'],
    ];

    public const REGIONS = ['upper' => 'Arcada superior', 'lower' => 'Arcada inferior', 'anterior' => 'Anterior', 'posterior' => 'Posterior', 'full' => 'Boca toda'];

    protected function casts(): array
    {
        return ['is_sample' => 'boolean', 'acquired_on' => 'date', 'description' => 'encrypted', 'dicom' => 'encrypted:array'];
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AnalysisRun::class, 'exam_id')->latest('id');
    }

    public function latestRun(): ?AnalysisRun
    {
        return $this->runs()->first();
    }

    public function modalityLabel(): string
    {
        return self::MODALITIES[$this->modality] ?? self::MODALITIES['other'];
    }

    public function analyzable(): bool
    {
        return in_array($this->modality, self::ANALYZABLE, true);
    }

    public function acquiredLabel(): string
    {
        return $this->acquired_on ? $this->acquired_on->format('d/m/Y') : 'Data não informada';
    }

    // Região legível: palavra-chave ou dentes FDI ("36", "34-36", "36, 37").
    public function regionLabel(): ?string
    {
        if ($this->region === null || $this->region === '') {
            return null;
        }

        return self::REGIONS[$this->region] ?? 'Dentes '.$this->region;
    }

    public function viewLabel(): ?string
    {
        return $this->view ? (self::VIEWS[$this->modality][$this->view] ?? null) : null;
    }

    /**
     * Valida e normaliza os metadados de um arquivo. Retorna [dados, erros].
     * Datas ausentes continuam ausentes ("Data não informada"); nada é inventado.
     */
    public static function normalizeMeta(array $in): array
    {
        $errors = [];
        $modality = is_string($in['modality'] ?? null) ? $in['modality'] : '';
        if (! array_key_exists($modality, self::MODALITIES)) {
            return [[], ['modality' => 'Escolha o tipo do arquivo.']];
        }
        $out = ['modality' => $modality, 'acquired_on' => null, 'region' => null, 'laterality' => null, 'view' => null, 'description' => null];

        $date = trim((string) ($in['acquired_on'] ?? ''));
        if ($date !== '') {
            $d = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ? Carbon::createFromFormat('!Y-m-d', $date) : false;
            if (! $d || $d->format('Y-m-d') !== $date || $d->year < 1950) {
                $errors['acquired_on'] = 'Data de aquisição inválida.';
            } elseif ($d->isAfter(Carbon::today()->addDay())) {
                $errors['acquired_on'] = 'A data de aquisição não pode estar no futuro.';
            } else {
                $out['acquired_on'] = $date;
            }
        }

        $region = self::normalizeRegion($in['region'] ?? null);
        if ($region === false) {
            $errors['region'] = 'Região inválida. Use dentes FDI (ex.: 36, 34-36) ou escolha uma região.';
        } else {
            $out['region'] = $region;
        }

        $lat = (string) ($in['laterality'] ?? '');
        if ($lat !== '') {
            if (! array_key_exists($lat, self::LATERALITY)) {
                $errors['laterality'] = 'Lado inválido.';
            } else {
                $out['laterality'] = $lat;
            }
        }

        $view = (string) ($in['view'] ?? '');
        if ($view !== '') {
            if (! array_key_exists($view, self::VIEWS[$modality] ?? [])) {
                $errors['view'] = 'Vista inválida para este tipo de arquivo.';
            } else {
                $out['view'] = $view;
            }
        }

        $desc = trim((string) ($in['description'] ?? ''));
        if (mb_strlen($desc) > 200) {
            $errors['description'] = 'Descrição com no máximo 200 caracteres.';
        } elseif ($desc !== '') {
            $out['description'] = $desc;
        }

        return [$out, $errors];
    }

    // null = sem região; false = inválida; string = normalizada.
    public static function normalizeRegion(mixed $raw): string|false|null
    {
        $r = is_string($raw) ? trim($raw) : '';
        if ($r === '') {
            return null;
        }
        if (array_key_exists($r, self::REGIONS)) {
            return $r;
        }
        $r = str_replace(['–', '—', ' '], ['-', '-', ''], $r);
        if (! preg_match('/^\d{2}(?:[-,]\d{2}){0,15}$/D', $r) || strlen($r) > 40) {
            return false;
        }
        foreach (preg_split('/[-,]/', $r) as $tooth) {
            if (! Fdi::valid($tooth)) {
                return false;
            }
        }

        return str_replace(',', ', ', $r);
    }

    // go-vision/users/{owner}/patients/{patient}/cases/{case}/exams/{exam}/ — só IDs, nenhum dado pessoal.
    public function dir(): string
    {
        $case = $this->caseFile;

        return sprintf('users/%d/patients/%d/cases/%d/exams/%d', $this->owner_id, $case->patient_id, $case->id, $this->id);
    }

    public function originalPath(): string
    {
        $ext = config('govision.upload.mimes')[$this->mime] ?? 'bin';

        return $this->dir().'/original.'.$ext;
    }

    public function isDicom(): bool
    {
        return $this->source_format === 'dicom';
    }

    // Original DICOM guardado ao lado da imagem de exibição (original.png).
    public function dicomPath(): string
    {
        return $this->dir().'/source.dcm';
    }

    public function marks(): HasMany
    {
        return $this->hasMany(ExamMark::class, 'exam_id')->orderByDesc('version');
    }

    // Espaçamento declarado no DICOM (mm/pixel [linha, coluna]); null = sem calibração.
    public function spacing(): ?array
    {
        $d = $this->dicom ?? [];

        return $d['pixel_spacing'] ?? $d['imager_pixel_spacing'] ?? null;
    }

    public function runDir(int $runId): string
    {
        return $this->dir().'/runs/'.$runId;
    }
}
