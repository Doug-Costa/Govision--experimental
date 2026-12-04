<?php

namespace App\GoVision\Upload;

final readonly class InspectedImage
{
    public function __construct(public string $bytes, public string $mime, public int $width, public int $height, public string $sha256) {}
}
