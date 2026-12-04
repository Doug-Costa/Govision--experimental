<?php

namespace App\GoVision\Phase;

// Memória do caso: estado clínico estruturado que avança fase a fase.
// Só a fase selada escreve aqui, e só com os itens que o profissional manteve.
// Cada problema e item de plano guarda sua história por fase (pesquisa temporal).
final class CaseMemory
{
    public const SCHEMA = 'gv_case_memory_v1';

    // Situação na fase → estado do problema na memória.
    private const PROBLEM_STATE = ['new' => 'active', 'persisting' => 'active', 'worsened' => 'active', 'improved' => 'monitoring', 'resolved' => 'resolved'];

    // Situação proposta para o item → estado no plano.
    private const PLAN_STATE = ['proposed' => 'planned', 'continue' => 'planned', 'completed' => 'done', 'discontinue' => 'discontinued'];

    public const PROBLEM_LABELS = ['active' => 'Ativo', 'monitoring' => 'Em acompanhamento', 'resolved' => 'Resolvido'];

    public const PLAN_LABELS = ['planned' => 'Planejado', 'done' => 'Realizado', 'discontinued' => 'Descontinuado'];

    public static function empty(): array
    {
        return ['schema' => self::SCHEMA, 'phase' => 0, 'problems' => [], 'plan' => []];
    }

    /**
     * @param  string[]  $keepProblems  chaves de problemas mantidas pelo revisor
     * @param  string[]  $keepPlan  chaves de itens de plano mantidas pelo revisor
     */
    public static function apply(array $before, array $proposal, int $phase, array $keepProblems, array $keepPlan, string $at): array
    {
        $problems = collect($before['problems'] ?? [])->keyBy('key')->all();
        foreach ($proposal['problems'] ?? [] as $p) {
            if (! in_array($p['key'], $keepProblems, true)) {
                continue;
            }
            $old = $problems[$p['key']] ?? ['key' => $p['key'], 'since_phase' => $phase, 'history' => []];
            $old['history'][] = ['phase' => $phase, 'change' => $p['status'], 'certainty' => $p['certainty'], 'at' => $at];
            $problems[$p['key']] = [
                'key' => $p['key'], 'title' => $p['title'], 'teeth' => $p['teeth'], 'description' => $p['description'],
                'state' => self::PROBLEM_STATE[$p['status']] ?? 'active', 'last_change' => $p['status'],
                'since_phase' => $old['since_phase'], 'updated_phase' => $phase, 'history' => $old['history'],
            ];
        }

        $plan = collect($before['plan'] ?? [])->keyBy('key')->all();
        foreach ($proposal['plan_items'] ?? [] as $i) {
            if (! in_array($i['key'], $keepPlan, true)) {
                continue;
            }
            $old = $plan[$i['key']] ?? ['key' => $i['key'], 'since_phase' => $phase, 'history' => []];
            $state = self::PLAN_STATE[$i['status']] ?? 'planned';
            $old['history'][] = ['phase' => $phase, 'state' => $state, 'at' => $at];
            $plan[$i['key']] = [
                'key' => $i['key'], 'procedure' => $i['procedure'], 'teeth' => $i['teeth'],
                // Só referências a problemas que existem na memória resultante.
                'problem_keys' => $i['problem_keys'], 'priority' => $i['priority'], 'sequence' => $i['sequence'],
                'rationale' => $i['rationale'], 'state' => $state,
                'since_phase' => $old['since_phase'], 'updated_phase' => $phase, 'history' => $old['history'],
            ];
        }
        foreach ($plan as $k => $i) {
            $plan[$k]['problem_keys'] = array_values(array_filter($i['problem_keys'], fn ($pk) => isset($problems[$pk])));
        }
        ksort($problems);
        uasort($plan, fn ($a, $b) => [$a['state'] === 'planned' ? 0 : 1, $a['sequence'], $a['key']] <=> [$b['state'] === 'planned' ? 0 : 1, $b['sequence'], $b['key']]);

        return ['schema' => self::SCHEMA, 'phase' => $phase, 'problems' => array_values($problems), 'plan' => array_values($plan)];
    }

    // Visão compacta enviada ao modelo: sem histórico completo, só o necessário para dar continuidade.
    public static function compact(array $memory): array
    {
        return [
            'phase' => $memory['phase'] ?? 0,
            'problems' => array_map(fn ($p) => array_intersect_key($p, array_flip(['key', 'title', 'teeth', 'description', 'state', 'last_change', 'since_phase'])), $memory['problems'] ?? []),
            'plan' => array_map(fn ($i) => array_intersect_key($i, array_flip(['key', 'procedure', 'teeth', 'problem_keys', 'priority', 'sequence', 'state'])), $memory['plan'] ?? []),
        ];
    }
}
