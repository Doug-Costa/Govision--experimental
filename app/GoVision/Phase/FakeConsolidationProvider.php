<?php

namespace App\GoVision\Phase;

// Consolidação simulada e determinística: monta a proposta a partir dos achados
// revisados e da memória, sem ler imagens. Rotulada como simulação na interface.
// Pergunta com "[fake:phase_down]" simula falha do provedor.
final class FakeConsolidationProvider implements ConsolidationProvider
{
    public function consolidate(array $inputs, array $memory, array $images): array
    {
        if (str_contains($inputs['question'], '[fake:phase_down]')) {
            throw new PhaseFailure('timeout');
        }
        $known = collect($memory['problems'] ?? [])->keyBy('key');
        $problems = [];
        $plan = [];
        $seq = 1;
        foreach ($inputs['exams'] as $e) {
            foreach ($e['analysis']['findings'] ?? [] as $f) {
                $tooth = $f['fdi'] !== '' ? $f['fdi'] : ($f['teeth'] !== '' ? explode(',', $f['teeth'])[0] : 'geral');
                $key = 'achado-'.preg_replace('/[^a-z0-9]+/', '-', strtolower($tooth));
                if (isset($problems[$key])) {
                    continue;
                }
                $problems[$key] = [
                    'key' => $key, 'title' => $f['label'], 'teeth' => $f['fdi'] !== '' ? [$f['fdi']] : [],
                    'status' => $known->has($key) ? 'persisting' : 'new', 'certainty' => 'professional',
                    'description' => $f['description'] !== '' ? $f['description'] : $f['label'],
                    'basis' => [['kind' => 'exam', 'ref' => (string) $e['id']]],
                ];
                $plan[] = ['key' => 'conferir-'.$key, 'procedure' => 'Conferência clínica: '.$f['label'], 'teeth' => $problems[$key]['teeth'],
                    'problem_keys' => [$key], 'priority' => 'routine', 'sequence' => $seq++, 'status' => 'proposed',
                    'rationale' => 'Simulação: item derivado do achado revisado.'];
            }
        }
        // Problema da memória citado por uma nota com "resolvido" passa a resolvido.
        foreach ($inputs['notes'] as $n) {
            foreach ($known as $key => $p) {
                if (str_contains(mb_strtolower($n['body']), 'resolvid') && array_intersect($p['teeth'], self::teeth($n['body']))) {
                    $problems[$key] = ['key' => $key, 'title' => $p['title'], 'teeth' => $p['teeth'], 'status' => 'resolved', 'certainty' => 'professional',
                        'description' => 'Registrado como resolvido na informação clínica.', 'basis' => [['kind' => 'note', 'ref' => $n['note_key']], ['kind' => 'memory', 'ref' => $key]]];
                }
            }
        }
        $obs = [];
        foreach ($inputs['exams'] as $e) {
            if (! $e['analysis'] && isset($images[$e['id']])) {
                $obs[] = ['exam_id' => $e['id'], 'observation' => 'Simulação: imagem incluída na fase, sem leitura automática.', 'teeth' => [], 'certainty' => 'indeterminate'];
            }
        }

        return [
            'schema_version' => ConsolidationContract::VERSION,
            'summary' => 'Consolidação simulada com '.count($inputs['exams']).' exame(s) e '.count($inputs['notes']).' informação(ões) clínica(s).',
            'evolution' => ($memory['phase'] ?? 0) > 0 ? 'Comparada com a memória da fase '.$memory['phase'].'.' : 'Primeira fase do caso.',
            'problems' => array_values($problems),
            'image_observations' => $obs,
            'plan_items' => $plan,
            'limitations' => ['Simulação: conteúdo de exemplo, sem leitura de imagem por IA.'],
            'missing_information' => [],
        ];
    }

    private static function teeth(string $text): array
    {
        preg_match_all('/\b([1-8][1-8])\b/', $text, $m);

        return $m[1];
    }

    public function describe(): array
    {
        return ['driver' => 'fake', 'schema' => ConsolidationContract::SCHEMA_NAME, 'instructions' => ConsolidationContract::instructionsHash()];
    }
}
