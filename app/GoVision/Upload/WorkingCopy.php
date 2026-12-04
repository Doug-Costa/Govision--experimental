<?php

namespace App\GoVision\Upload;

// Cópia de trabalho com geometria registrada: reencodada em PNG (descarta
// EXIF/ICC/comentários) e reduzida ao lado máximo configurado. A escala é
// guardada para alinhar marcações com o original.
final class WorkingCopy
{
    public static function make(string $bytes): array
    {
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            throw new UploadRejected('UPLOAD_UNREADABLE');
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1.0, ((int) config('govision.working_copy.max_side')) / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
        ob_start();
        imagepng($dst, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($dst);

        return [
            'bytes' => $png,
            'mime' => 'image/png',
            'geometry' => ['base_width' => $w, 'base_height' => $h, 'width' => $nw, 'height' => $nh, 'scale' => round($scale, 6)],
            'sha256' => hash('sha256', $png),
        ];
    }
}
