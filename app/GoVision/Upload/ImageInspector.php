<?php

namespace App\GoVision\Upload;

use Illuminate\Http\UploadedFile;

// Contrato §1.3: transferência completa, limite de bytes, tipo real,
// decodificação e limite de pixels, tudo antes de qualquer fila.
final class ImageInspector
{
    public function inspectUpload(?UploadedFile $file): InspectedImage
    {
        if ($file === null) {
            throw new UploadRejected('UPLOAD_INTERRUPTED');
        }
        if (! $file->isValid()) {
            throw new UploadRejected(match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'UPLOAD_TOO_LARGE',
                UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_FILE => 'UPLOAD_INTERRUPTED',
                default => 'UPLOAD_UNREADABLE',
            });
        }
        $size = $file->getSize();
        if ($size === false || $size > config('govision.upload.max_bytes')) {
            throw new UploadRejected('UPLOAD_TOO_LARGE');
        }

        return $this->inspectBytes((string) file_get_contents($file->getRealPath()));
    }

    public function inspectBytes(string $bytes): InspectedImage
    {
        $len = strlen($bytes);
        if ($len === 0) {
            throw new UploadRejected('UPLOAD_INTERRUPTED');
        }
        if ($len > config('govision.upload.max_bytes')) {
            throw new UploadRejected('UPLOAD_TOO_LARGE');
        }
        // Tipo real pelo conteúdo, nunca pela extensão ou pelo Content-Type do navegador.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        if (! array_key_exists($mime, config('govision.upload.mimes'))) {
            throw new UploadRejected('UPLOAD_UNSUPPORTED_FORMAT');
        }
        $info = @getimagesizefromstring($bytes);
        if (! is_array($info) || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            throw new UploadRejected('UPLOAD_UNREADABLE');
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        // Pixels conferidos pelo cabeçalho ANTES de decodificar (evita bomba de descompressão).
        if ($w * $h > config('govision.upload.max_pixels')) {
            throw new UploadRejected('UPLOAD_DIMENSIONS_TOO_LARGE');
        }
        if (min($w, $h) < config('govision.upload.min_side')) {
            throw new UploadRejected('UPLOAD_UNREADABLE');
        }
        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            throw new UploadRejected('UPLOAD_UNREADABLE');
        }
        imagedestroy($img);

        return new InspectedImage($bytes, $mime, $w, $h, hash('sha256', $bytes));
    }
}
