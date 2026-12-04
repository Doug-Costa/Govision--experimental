<?php

namespace App\GoVision\Phase;

use App\GoVision\Visual\OpenAiVisualProvider;
use App\GoVision\Visual\ProviderFailure;
use Illuminate\Support\Facades\Http;

// Consolidação pela Responses API, com as mesmas regras do provedor visual:
// chave lida de arquivo, store=false, sem redirecionamento, conteúdo do caso
// marcado como dado. Imagens vão como cópias de trabalho (reencodadas, sem EXIF).
final class OpenAiConsolidationProvider implements ConsolidationProvider
{
    public function consolidate(array $inputs, array $memory, array $images): array
    {
        $cfg = config('govision.phase');
        $visual = config('govision.visual');
        $key = $this->key($visual['key_file'] ?? null);

        $content = [['type' => 'input_text', 'text' => self::casePacket($inputs, $memory)]];
        foreach ($images as $examId => $img) {
            $exam = collect($inputs['exams'])->firstWhere('id', $examId);
            $content[] = ['type' => 'input_text', 'text' => sprintf('Imagem do exame #%d (%s, aquisição %s%s):', $examId,
                $exam['modality'] ?? '?', $exam['acquired_on'] ?? 'não informada', ! empty($exam['region']) ? ', região '.$exam['region'] : '')];
            $content[] = ['type' => 'input_image', 'image_url' => 'data:'.$img['mime'].';base64,'.base64_encode($img['bytes']), 'detail' => $visual['image_detail']];
        }
        $body = [
            'model' => $cfg['model'],
            'store' => false,
            'instructions' => ConsolidationContract::INSTRUCTIONS,
            'input' => [['role' => 'user', 'content' => $content]],
            'text' => ['format' => ConsolidationContract::textFormat()],
        ];
        $options = ['allow_redirects' => false];
        if (! empty($visual['proxy'])) {
            $options['proxy'] = $visual['proxy'];
        }
        try {
            $res = Http::withToken($key)->withOptions($options)->acceptJson()
                ->connectTimeout(10)->timeout($cfg['timeout'])->post($visual['endpoint'], $body);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new PhaseFailure('timeout');
        } catch (\Throwable) {
            throw new PhaseFailure('http');
        } finally {
            unset($key, $body, $content);
        }
        if (strlen($res->body()) > $cfg['max_response_bytes']) {
            throw new PhaseFailure('incomplete');
        }
        if (! $res->successful()) {
            throw new PhaseFailure('http'.$res->status());
        }
        try {
            return OpenAiVisualProvider::extract($res->json());
        } catch (ProviderFailure $e) {
            throw new PhaseFailure($e->reason ?? 'decode');
        }
    }

    // Texto estruturado do caso. Os campos livres já chegam sem identificadores (NotesSanitizer).
    public static function casePacket(array $inputs, array $memory): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT;
        $exams = array_map(fn ($e) => [
            'id' => $e['id'], 'modalidade' => $e['modality'], 'aquisicao' => $e['acquired_on'] ?? 'não informada',
            'regiao' => $e['region'], 'lado' => $e['laterality'], 'vista' => $e['view'], 'descricao' => $e['description'],
            'achados_revisados' => $e['analysis']['findings'] ?? null,
            'resumo_da_analise' => $e['analysis']['summary'] ?? null,
        ], $inputs['exams']);
        $notes = array_map(fn ($n) => ['note_key' => $n['note_key'], 'categoria' => $n['category'], 'data' => $n['noted_on'] ?? 'não informada', 'texto' => $n['body']], $inputs['notes']);

        return "MEMÓRIA SELADA DO CASO (fases anteriores):\n".json_encode(CaseMemory::compact($memory), $flags)
            ."\n\nEXAMES SELECIONADOS:\n".json_encode($exams, $flags)
            ."\n\nINFORMAÇÕES CLÍNICAS REGISTRADAS:\n".json_encode($notes, $flags)
            ."\n\nPERGUNTA DESTA FASE:\n".($inputs['question'] !== '' ? $inputs['question'] : '(não informada)');
    }

    public function describe(): array
    {
        return ['driver' => 'openai', 'model' => config('govision.phase.model'), 'endpoint_host' => parse_url((string) config('govision.visual.endpoint'), PHP_URL_HOST),
            'schema' => ConsolidationContract::SCHEMA_NAME, 'instructions' => ConsolidationContract::instructionsHash()];
    }

    private function key(?string $file): string
    {
        if (! is_string($file) || $file === '' || ! is_readable($file)) {
            throw new PhaseFailure('config');
        }
        $key = trim((string) file_get_contents($file));
        if (! preg_match('/^sk-[A-Za-z0-9_\-]{20,}$/D', $key)) {
            throw new PhaseFailure('config');
        }

        return $key;
    }
}
