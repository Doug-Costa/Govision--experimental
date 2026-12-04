<?php

namespace App\GoVision\Dicom;

use App\GoVision\Upload\InspectedImage;

final readonly class DicomImport
{
    public function __construct(
        public InspectedImage $display,
        public string $source,
        public string $sourceSha256,
        public string $orthancId,
        public array $meta,
        public ?string $modality,
        public ?string $studyDate,
    ) {}
}
