<?php

namespace App\GoVision\Phase;

use App\GoVision\Fdi;

// Saída do modelo é dado não confiável: normaliza, limita e só aceita referências
// às entradas realmente selecionadas e à memória. Nada aqui inventa conteúdo clínico.
final class ConsolidationValidator
{
    public const MAX_PROBLEMS = 30;

    public const MAX_PLAN = 40;

    public const MAX_OBS = 24;

    public function validate(array $out, array $inputs, array $memory): array
    {
        if (($out['schema_version'] ?? null) !== ConsolidationContract::VERSION || ! is_array($out['problems'] ?? null) || ! is_array($out['plan_items'] ?? null)) {
            throw new PhaseFailure('schema');
        }
        $examIds = array_column($inputs['exams'], 'id');
        $noteKeys = array_column($inputs['notes'], 'note_key');
        $memProblems = array_column($memory['problems'] ?? [], 'key');
        $memPlan = array_column($memory['plan'] ?? [], 'key');

        $problems = [];
        foreach (array_slice($out['problems'], 0, self::MAX_PROBLEMS) as $p) {
            if (! is_array($p) || self::text($p['title'] ?? '', 200) === '') {
                continue;
            }
            $key = self::uniqueKey(self::key($p['key'] ?? '', $p['title']), array_keys($problems));
            $basis = [];
            foreach (is_array($p['basis'] ?? null) ? $p['basis'] : [] as $b) {
                $kind = $b['kind'] ?? '';
                $ref = (string) ($b['ref'] ?? '');
                $ok = match ($kind) {
                    'exam' => in_array((int) $ref, $examIds, true) && ctype_digit($ref),
                    'note' => in_array($ref, $noteKeys, true),
                    'memory' => in_array($ref, $memProblems, true),
                    default => false,
                };
                if ($ok) {
                    $basis[$kind.':'.$ref] = ['kind' => $kind, 'ref' => $ref];
                }
            }
            $status = in_array($p['status'] ?? null, ConsolidationContract::PROBLEM_STATUS, true) ? $p['status'] : 'new';
            // "persiste/melhorou/piorou/resolvido" só faz sentido para problema que já está na memória.
            if ($status !== 'new' && ! in_array($key, $memProblems, true)) {
                $status = 'new';
            }
            $certainty = in_array($p['certainty'] ?? null, ConsolidationContract::CERTAINTY, true) ? $p['certainty'] : 'indeterminate';
            // "professional" exige base em achado revisado ou nota.
            if ($certainty === 'professional' && ! collect($basis)->contains(fn ($b) => $b['kind'] === 'note' || ($b['kind'] === 'exam' && self::examReviewed($inputs, (int) $b['ref'])))) {
                $certainty = 'descriptive';
            }
            $problems[$key] = [
                'key' => $key, 'title' => self::text($p['title'], 200), 'teeth' => self::teeth($p['teeth'] ?? []),
                'status' => $status, 'certainty' => $certainty, 'description' => self::text($p['description'] ?? '', 1200),
                'basis' => array_values($basis), 'unsupported' => $basis === [],
            ];
        }

        $known = array_merge(array_keys($problems), $memProblems);
        $plan = [];
        foreach (array_slice($out['plan_items'], 0, self::MAX_PLAN) as $i) {
            if (! is_array($i) || self::text($i['procedure'] ?? '', 300) === '') {
                continue;
            }
            $key = self::uniqueKey(self::key($i['key'] ?? '', $i['procedure']), array_keys($plan));
            $status = in_array($i['status'] ?? null, ConsolidationContract::PLAN_STATUS, true) ? $i['status'] : 'proposed';
            if ($status !== 'proposed' && ! in_array($key, $memPlan, true)) {
                $status = 'proposed';
            }
            $plan[$key] = [
                'key' => $key, 'procedure' => self::text($i['procedure'], 300), 'teeth' => self::teeth($i['teeth'] ?? []),
                'problem_keys' => array_values(array_unique(array_filter(array_map('strval', is_array($i['problem_keys'] ?? null) ? $i['problem_keys'] : []), fn ($k) => in_array($k, $known, true)))),
                'priority' => in_array($i['priority'] ?? null, ConsolidationContract::PRIORITY, true) ? $i['priority'] : 'routine',
                'sequence' => max(1, min(99, (int) ($i['sequence'] ?? 1))), 'status' => $status,
                'rationale' => self::text($i['rationale'] ?? '', 800),
            ];
        }
        uasort($plan, fn ($a, $b) => [$a['sequence'], $a['key']] <=> [$b['sequence'], $b['key']]);

        $obs = [];
        foreach (array_slice(is_array($out['image_observations'] ?? null) ? $out['image_observations'] : [], 0, self::MAX_OBS) as $o) {
            if (! in_array((int) ($o['exam_id'] ?? 0), $examIds, true) || self::text($o['observation'] ?? '', 800) === '') {
                continue;
            }
            $obs[] = ['exam_id' => (int) $o['exam_id'], 'observation' => self::text($o['observation'], 800), 'teeth' => self::teeth($o['teeth'] ?? []),
                'certainty' => ($o['certainty'] ?? '') === 'descriptive' ? 'descriptive' : 'indeterminate'];
        }

        // Identificadores internos (note_key de 32 caracteres) não aparecem no texto clínico.
        $scrub = fn (string $s) => trim(preg_replace(['/\s*\((?:[^()]{0,24}\s)?[a-z0-9]{32}\)/', '/\b[a-z0-9]{32}\b/'], ['', 'informação clínica'], $s));
        foreach ($problems as $k => $p) {
            $problems[$k]['description'] = $scrub($p['description']);
        }
        foreach ($plan as $k => $i) {
            $plan[$k]['rationale'] = $scrub($i['rationale']);
        }

        return [
            'schema_version' => ConsolidationContract::VERSION,
            'summary' => $scrub(self::text($out['summary'] ?? '', 3000)),
            'evolution' => $scrub(self::text($out['evolution'] ?? '', 3000)),
            'problems' => array_values($problems),
            'image_observations' => $obs,
            'plan_items' => array_values($plan),
            'limitations' => self::lines($out['limitations'] ?? []),
            'missing_information' => self::lines($out['missing_information'] ?? []),
        ];
    }

    private static function examReviewed(array $inputs, int $id): bool
    {
        $e = collect($inputs['exams'])->firstWhere('id', $id);

        return (bool) (($e['analysis'] ?? null) || ($e['cephalometry'] ?? null));
    }

    private static function text(mixed $s, int $max): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', is_string($s) ? $s : '') ?? ''), 0, $max);
    }

    private static function lines(mixed $list): array
    {
        return array_values(array_filter(array_map(fn ($l) => self::text($l, 400), array_slice(is_array($list) ? $list : [], 0, 12))));
    }

    private static function teeth(mixed $list): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($t) => Fdi::normalize($t), is_array($list) ? array_slice($list, 0, 32) : []))));
    }

    private static function key(mixed $key, string $fallback): string
    {
        $k = strtolower(trim(is_string($key) ? $key : ''));
        if (! preg_match('/^[a-z0-9][a-z0-9-]{1,47}$/D', $k)) {
            $k = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(\Illuminate\Support\Str::ascii($fallback))), '-');
            $k = substr($k !== '' ? $k : 'item', 0, 40);
        }

        return $k;
    }

    private static function uniqueKey(string $k, array $taken): string
    {
        $base = $k;
        for ($n = 2; in_array($k, $taken, true); $n++) {
            $k = substr($base, 0, 44).'-'.$n;
        }

        return $k;
    }
}
