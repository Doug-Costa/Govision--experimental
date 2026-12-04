<?php

namespace App\Models\GoVision;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Volume 3D do caso (CBCT/TC). O arquivo fica no disco do GO Vision; o Slicer recebe uma cópia por tarefa.
class Volume extends Model
{
    protected $table = 'gv_volumes';

    protected $fillable = ['owner_id', 'case_id', 'title', 'acquired_on', 'format', 'sha256', 'bytes', 'status', 'geometry', 'error', 'idempotency_key'];

    public const FORMATS = ['nrrd' => '.nrrd', 'nifti' => '.nii.gz', 'dicom_zip' => '.zip'];

    public const FORMAT_LABELS = ['nrrd' => 'NRRD', 'nifti' => 'NIfTI', 'dicom_zip' => 'Série DICOM (zip)'];

    protected function casts(): array
    {
        return ['acquired_on' => 'date', 'geometry' => 'encrypted:array'];
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(SlicerJob::class, 'volume_id')->latest('id');
    }

    public function dir(): string
    {
        $c = $this->caseFile;

        return sprintf('users/%d/patients/%d/cases/%d/volumes/%d', $this->owner_id, $c->patient_id, $c->id, $this->id);
    }

    public function sourcePath(): string
    {
        return $this->dir().'/source'.self::FORMATS[$this->format];
    }

    public function previewPath(): string
    {
        return $this->dir().'/preview.png';
    }

    public function acquiredLabel(): string
    {
        return $this->acquired_on ? $this->acquired_on->format('d/m/Y') : 'Data não informada';
    }
}
