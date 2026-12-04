<?php

namespace App\GoVision\Visual;

// Provedor simulado e determinístico para desenvolvimento e testes de aceite (§7).
// Gatilhos pelas observações: [fake:not_radiograph], [fake:wrong_modality],
// [fake:insufficient], [fake:undetermined], [fake:timeout], [fake:refusal],
// [fake:invalid]. Sem gatilho: rascunho da região do 36.
final class FakeVisualProvider implements VisualProvider
{
    public function analyze(string $imageBytes, string $mime, string $notes): array
    {
        if (preg_match('/\[fake:(\w+)\]/', $notes, $m)) {
            return match ($m[1]) {
                'not_radiograph' => self::rejection('NOT_RADIOGRAPH', 'non_radiograph', 'unknown', 'Imagem sem padrão radiográfico.'),
                'wrong_modality' => self::rejection('WRONG_MODALITY', 'other_radiograph', 'adequate', 'Radiografia intraoral, não panorâmica.'),
                'insufficient' => self::rejection('INSUFFICIENT_QUALITY', 'panoramic_dental_2d', 'insufficient', 'Desfoque extenso compromete a leitura.'),
                'undetermined' => self::rejection('UNDETERMINED_INPUT', 'unknown', 'unknown', 'Não foi possível determinar a modalidade.'),
                'timeout' => throw new ProviderFailure('timeout'),
                'refusal' => throw new ProviderFailure('refusal'),
                'invalid' => ['schema_version' => '1', 'code' => 'VISUAL_DRAFT_READY', 'findings' => 'x'],
                default => self::draft(),
            };
        }

        return self::draft();
    }

    public function describe(): array
    {
        return ['driver' => 'fake', 'model' => 'fixture', 'schema' => 'go_vision_visual_v1'];
    }

    public static function draft(): array
    {
        return [
            'schema_version' => '1',
            'code' => 'VISUAL_DRAFT_READY',
            'modality' => 'panoramic_dental_2d',
            'quality' => 'limited',
            'laterality' => 'presumed',
            'summary' => 'Região do 36 a esclarecer.',
            'limitations' => ['Sobreposição limita a avaliação do contato 35/36.'],
            'findings' => [[
                'id' => 'f1',
                'fdi' => '36',
                'region' => 'coroa do primeiro molar inferior esquerdo',
                'label' => 'Região coronária a esclarecer',
                'description' => 'Região coronária do 36 a esclarecer. A panorâmica limita a avaliação coronária e proximal.',
                'review_question' => 'Correlacionar com o exame clínico e conferir o contato proximal.',
                'certainty' => 'indeterminate',
                'category' => 'restorative',
                'teeth' => '36',
                'marker' => ['x' => 0.655, 'y' => 0.70, 'r' => 0.07],
            ]],
            'report' => [
                'teeth_present' => ['16', '26', '36', '46'],
                'teeth_not_identified' => ['18', '28', '38', '48'],
                'teeth_notes' => 'Sem dentes inclusos identificáveis.',
                'dental_periapical' => 'Imagem radiopaca coronária no 36, sugestiva de material restaurador.',
                'periodontium' => 'Cristas ósseas globalmente preservadas nas regiões interpretáveis.',
                'adjacent_structures' => [['structure' => 'ATM', 'observation' => 'Cabeças da mandíbula fora do campo útil.']],
                'priorities' => ['Conferir o 36 no exame clínico; considerar interproximal se houver dúvida.'],
            ],
            'query_topics' => [[
                'finding_ids' => ['f1'],
                'query' => 'Limitações da panorâmica na avaliação coronária e proximal de molares inferiores.',
            ]],
        ];
    }

    private static function rejection(string $code, string $modality, string $quality, string $limitation): array
    {
        return ['schema_version' => '1', 'code' => $code, 'modality' => $modality, 'quality' => $quality, 'laterality' => 'unknown', 'summary' => '', 'limitations' => [$limitation], 'findings' => [], 'report' => null, 'query_topics' => []];
    }
}
