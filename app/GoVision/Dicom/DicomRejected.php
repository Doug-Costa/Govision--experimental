<?php

namespace App\GoVision\Dicom;

final class DicomRejected extends \RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
