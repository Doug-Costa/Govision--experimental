<?php

namespace App\GoVision\Dicom;

use App\GoVision\Upload\ImageInspector;
use App\GoVision\Upload\UploadRejected;

// Entrada DICOM (fase 3 do experimento): triagem local do cabeçalho, arquivo no Orthanc
// privado e uma imagem de exibição PNG que segue pelo fluxo normal (GPT, fases, galeria).
// Metadados guardados são só técnicos; nome/ID do paciente do cabeçalho nunca são copiados.
final class DicomImporter
{
    public function __construct(private readonly OrthancClient $orthanc, private readonly ImageInspector $inspector) {}

    /** @throws DicomRejected */
    public function import(string $bytes): DicomImport
    {
        if (strlen($bytes) > config('govision.dicom.max_bytes')) {
            throw new DicomRejected('DICOM_TOO_LARGE');
        }
        $h = DicomHeader::parse($bytes);
        if ((int) ($h['SamplesPerPixel'] ?? 1) !== 1 && ! in_array($h['PhotometricInterpretation'] ?? '', ['RGB', 'YBR_FULL', 'YBR_FULL_422'], true)) {
            throw new DicomRejected('DICOM_NOT_IMAGE');
        }
        $id = $this->orthanc->store($bytes);
        try {
            $display = $this->inspector->inspectBytes($this->orthanc->preview($id));
        } catch (UploadRejected) {
            throw new DicomRejected('DICOM_PREVIEW_FAILED');
        }

        $spacing = self::spacing($h['PixelSpacing'] ?? null);
        $imager = self::spacing($h['ImagerPixelSpacing'] ?? null);
        $date = self::date($h['StudyDate'] ?? null);
        $meta = [
            'modality' => self::short($h['Modality'] ?? null, 8),
            'sop_class' => self::short($h['SOPClassUID'] ?? null, 64),
            'transfer_syntax' => self::short($h['TransferSyntaxUID'] ?? null, 64),
            'rows' => (int) $h['Rows'], 'columns' => (int) $h['Columns'],
            'bits_stored' => isset($h['BitsStored']) ? (int) $h['BitsStored'] : null,
            'photometric' => self::short($h['PhotometricInterpretation'] ?? null, 16),
            'pixel_spacing' => $spacing, 'imager_pixel_spacing' => $imager,
            // Calibração: espaçamento declarado no arquivo; não foi verificado com objeto de referência.
            'calibration' => $spacing ? 'pixel_spacing' : ($imager ? 'imager_pixel_spacing' : 'none'),
            'study_date' => $date,
            'series_description' => self::short($h['SeriesDescription'] ?? null, 64),
            'manufacturer' => self::short($h['Manufacturer'] ?? null, 64),
            'identifiers_present' => trim((string) ($h['PatientName'] ?? '')) !== '' || trim((string) ($h['PatientID'] ?? '')) !== '',
        ];

        return new DicomImport($display, $bytes, hash('sha256', $bytes), $id, $meta, self::modality($meta['modality']), $date);
    }

    public static function modality(?string $m): ?string
    {
        return match ($m) {
            'IO' => 'periapical',
            'PX' => 'panoramic',
            'XC' => 'intraoral_photo',
            default => null,
        };
    }

    private static function spacing(mixed $v): ?array
    {
        $p = array_map('trim', explode('\\', (string) $v));
        if (count($p) !== 2 || ! is_numeric($p[0]) || ! is_numeric($p[1]) || (float) $p[0] <= 0 || (float) $p[1] <= 0 || (float) $p[0] > 10) {
            return null;
        }

        return [(float) $p[0], (float) $p[1]]; // mm por pixel: [linha, coluna]
    }

    private static function date(mixed $v): ?string
    {
        $v = (string) $v;
        if (! preg_match('/^(\d{4})(\d{2})(\d{2})$/D', $v, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 1950) {
            return null;
        }
        $d = $m[1].'-'.$m[2].'-'.$m[3];

        return $d <= now()->addDay()->format('Y-m-d') ? $d : null;
    }

    private static function short(mixed $v, int $max): ?string
    {
        $v = trim(preg_replace('/[^\x20-\x7E]/', '', (string) $v));

        return $v === '' ? null : substr($v, 0, $max);
    }
}
