<?php

namespace App\GoVision\Upload;

final class UploadRejected extends \RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
