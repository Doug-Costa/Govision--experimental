<?php

namespace App\GoVision\Dicom;

// Leitura mínima do cabeçalho DICOM (Part 10) para triagem antes do arquivo de imagens:
// assinatura, sintaxe de transferência e as poucas tags que o GO Vision usa.
// Para no PixelData; não decodifica pixels (isso fica com o Orthanc / visualizador).
final class DicomHeader
{
    private const TAGS = [
        '00020010' => 'TransferSyntaxUID', '00080016' => 'SOPClassUID', '00080018' => 'SOPInstanceUID',
        '00080020' => 'StudyDate', '00080060' => 'Modality', '00080070' => 'Manufacturer', '0008103E' => 'SeriesDescription',
        '00100010' => 'PatientName', '00100020' => 'PatientID', '00100030' => 'PatientBirthDate',
        '0020000D' => 'StudyInstanceUID', '0020000E' => 'SeriesInstanceUID',
        '00280002' => 'SamplesPerPixel', '00280004' => 'PhotometricInterpretation', '00280008' => 'NumberOfFrames',
        '00280010' => 'Rows', '00280011' => 'Columns', '00280030' => 'PixelSpacing', '00181164' => 'ImagerPixelSpacing',
        '00280100' => 'BitsAllocated', '00280101' => 'BitsStored', '00080068' => 'PresentationIntentType',
    ];

    private const US = ['00280002', '00280010', '00280011', '00280100', '00280101'];

    // VRs com comprimento de 4 bytes no VR explícito.
    private const LONG_VR = ['OB', 'OD', 'OF', 'OL', 'OV', 'OW', 'SQ', 'SV', 'UC', 'UN', 'UR', 'UT', 'UV'];

    public static function looksLikeDicom(string $bytes): bool
    {
        return strlen($bytes) > 132 && substr($bytes, 128, 4) === 'DICM';
    }

    /** @throws DicomRejected */
    public static function parse(string $bytes): array
    {
        if (! self::looksLikeDicom($bytes)) {
            throw new DicomRejected('DICOM_NOT_PART10');
        }
        $out = [];
        $pos = 132;
        $len = strlen($bytes);
        $explicit = true;
        $hasPixels = false;
        for ($guard = 0; $pos + 8 <= $len && $guard < 5000; $guard++) {
            $group = unpack('v', substr($bytes, $pos, 2))[1];
            $elem = unpack('v', substr($bytes, $pos + 2, 2))[1];
            $tag = sprintf('%04X%04X', $group, $elem);
            // Grupo 0002 é sempre VR explícito; depois segue a sintaxe declarada.
            $isExplicit = $group === 0x0002 ? true : $explicit;
            if ($tag === '7FE00010') {
                $hasPixels = true;
                break;
            }
            if ($isExplicit) {
                $vr = substr($bytes, $pos + 4, 2);
                if (! preg_match('/^[A-Z]{2}$/', $vr)) {
                    throw new DicomRejected('DICOM_UNREADABLE');
                }
                if (in_array($vr, self::LONG_VR, true)) {
                    $vlen = unpack('V', substr($bytes, $pos + 8, 4))[1];
                    $start = $pos + 12;
                } else {
                    $vlen = unpack('v', substr($bytes, $pos + 6, 2))[1];
                    $start = $pos + 8;
                }
            } else {
                $vr = null;
                $vlen = unpack('V', substr($bytes, $pos + 4, 4))[1];
                $start = $pos + 8;
            }
            // Sequência/elemento de comprimento indefinido: o cabeçalho de que precisamos já passou.
            if ($vlen === 0xFFFFFFFF) {
                if ($vr === 'SQ' || $vr === null) {
                    $end = strpos($bytes, "\xFE\xFF\xDD\xE0", $start);
                    if ($end === false) {
                        throw new DicomRejected('DICOM_UNREADABLE');
                    }
                    $pos = $end + 8;

                    continue;
                }
                throw new DicomRejected('DICOM_UNREADABLE');
            }
            if ($start + $vlen > $len) {
                throw new DicomRejected('DICOM_UNREADABLE');
            }
            if (isset(self::TAGS[$tag])) {
                $raw = substr($bytes, $start, $vlen);
                $out[self::TAGS[$tag]] = in_array($tag, self::US, true) && $vlen === 2
                    ? unpack('v', $raw)[1]
                    : trim(rtrim($raw, "\0"));
            }
            if ($tag === '00020010') {
                $ts = trim(rtrim(substr($bytes, $start, $vlen), "\0"));
                $explicit = $ts !== '1.2.840.10008.1.2';
                if ($ts === '1.2.840.10008.1.2.2') {
                    throw new DicomRejected('DICOM_UNSUPPORTED_SYNTAX'); // big endian (aposentada)
                }
            }
            $pos = $start + $vlen;
        }
        if (! $hasPixels || empty($out['Rows']) || empty($out['Columns'])) {
            throw new DicomRejected('DICOM_NOT_IMAGE');
        }
        if ((int) ($out['NumberOfFrames'] ?? 1) > 1) {
            throw new DicomRejected('DICOM_MULTIFRAME');
        }

        return $out;
    }
}
