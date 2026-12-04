<?php

namespace App\GoVision;

use App\Models\GoVision\Exam;

// Para a demo, a panorâmica de exemplo traz uma marcação já revisada (§1.6).
// Liga achados com FDI conhecido a uma geometria normalizada do exemplo.
final class SampleFixture
{
    // Posições normalizadas (0..1) na panorâmica de exemplo, por dente FDI.
    private const POINTS = ['36' => [0.655, 0.70, 0.035]];

    public static function annotations(array $visual, Exam $exam): array
    {
        $out = [];
        foreach ($visual['findings'] as $f) {
            if (! isset(self::POINTS[$f['fdi'] ?? ''])) {
                continue;
            }
            [$x, $y, $r] = self::POINTS[$f['fdi']];
            $out[] = [
                'finding_id' => $f['id'],
                'image_revision_id' => 'exam-'.$exam->id.'-original',
                'base_width' => $exam->width,
                'base_height' => $exam->height,
                'shape' => 'circle',
                'coords' => ['x' => $x, 'y' => $y, 'r' => $r],
                'color' => '#ffffff',
                'label' => ($f['teeth'] ?? '') !== '' ? $f['teeth'] : $f['fdi'],
                'category' => $f['category'] ?? 'other',
                'review_status' => 'reviewed',
                'source' => 'sample_fixture',
            ];
        }

        return $out;
    }
}
