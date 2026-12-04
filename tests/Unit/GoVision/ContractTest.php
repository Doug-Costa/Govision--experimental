<?php

namespace Tests\Unit\GoVision;

use App\GoVision\Evidence\EvidenceUnavailable;
use App\GoVision\Evidence\EvidenceValidator;
use App\GoVision\Messages;
use App\GoVision\NotesSanitizer;
use App\GoVision\Support\FictitiousData;
use App\GoVision\Visual\FakeVisualProvider;
use App\GoVision\Visual\InvalidVisualOutput;
use App\GoVision\Visual\OpenAiVisualProvider;
use App\GoVision\Visual\ProviderFailure;
use App\GoVision\Visual\VisualContract;
use App\GoVision\Visual\VisualResultValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ContractTest extends TestCase
{
    public function test_contract_example_is_valid(): void
    {
        $r = (new VisualResultValidator)->validate(FakeVisualProvider::draft());
        $this->assertSame('VISUAL_DRAFT_READY', $r['code']);
    }

    public function test_schema_is_strict_everywhere(): void
    {
        $f = VisualContract::textFormat();
        $this->assertTrue($f['strict']);
        $walk = function (array $node) use (&$walk) {
            if (($node['type'] ?? null) === 'object') {
                $this->assertFalse($node['additionalProperties']);
                $this->assertEqualsCanonicalizing(array_keys($node['properties']), $node['required']);
                foreach ($node['properties'] as $p) {
                    $walk($p);
                }
            }
            if (($node['type'] ?? null) === 'array') {
                $walk($node['items']);
            }
        };
        $walk($f['schema']);
    }

    public static function invalidVisuals(): array
    {
        $ok = FakeVisualProvider::draft();
        $dupe = $ok;
        $dupe['findings'][] = $ok['findings'][0];
        $orphan = $ok;
        $orphan['query_topics'][0]['finding_ids'] = ['f9'];
        $rejWithFindings = $ok;
        $rejWithFindings['code'] = 'NOT_RADIOGRAPH';
        $rejSummary = array_merge($ok, ['code' => 'WRONG_MODALITY', 'findings' => [], 'query_topics' => []]);
        $extra = $ok + ['diagnosis' => 'x'];
        $badFdi = $ok;
        $badFdi['findings'][0]['fdi'] = 36; // tipo errado (FDI '99' vira null, ver PipelineTest)
        $badEnum = array_merge($ok, ['quality' => 'great']);
        $acceptedWrongModality = array_merge($ok, ['modality' => 'other_radiograph']);

        return [
            'duplicate id' => [$dupe], 'topic to missing finding' => [$orphan], 'rejection with findings' => [$rejWithFindings],
            'rejection with summary' => [$rejSummary], 'extra key' => [$extra], 'bad fdi' => [$badFdi], 'bad enum' => [$badEnum],
            'accepted non panoramic' => [$acceptedWrongModality], 'garbage' => [['schema_version' => '1', 'code' => 'VISUAL_DRAFT_READY', 'findings' => 'x']],
        ];
    }

    #[DataProvider('invalidVisuals')]
    public function test_inconsistent_visual_is_rejected(array $r): void
    {
        $this->expectException(InvalidVisualOutput::class);
        (new VisualResultValidator)->validate($r);
    }

    public function test_responses_envelope(): void
    {
        $json = json_encode(FakeVisualProvider::draft());
        $ok = ['status' => 'completed', 'output' => [['type' => 'reasoning'], ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $json]]]]];
        $this->assertSame('VISUAL_DRAFT_READY', OpenAiVisualProvider::extract($ok)['code']);

        foreach ([
            'refusal' => ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'no']]]]],
            'incomplete' => ['status' => 'incomplete', 'output' => []],
            'decode' => ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{oops']]]]],
        ] as $reason => $env) {
            try {
                OpenAiVisualProvider::extract($env);
                $this->fail($reason);
            } catch (ProviderFailure $e) {
                $this->assertSame($reason, $e->reason);
            }
        }
    }

    public function test_messages_never_come_from_provider(): void
    {
        $this->assertSame('ANALYSIS_UNAVAILABLE', Messages::for('anything the model said')['code']);
        $this->assertSame('replace', Messages::for('NOT_RADIOGRAPH')['action']);
        $this->assertSame('retry_evidence', Messages::for('EVIDENCE_UNAVAILABLE')['action']);
    }

    public function test_fictitious_data_rules(): void
    {
        $this->assertTrue(FictitiousData::isValidCpf('529.982.247-25'));   // CPF válido de exemplo público: recusado no cadastro
        $this->assertFalse(FictitiousData::isValidCpf('123.456.789-00'));  // dígitos inválidos: aceito como fictício
        $this->assertTrue(FictitiousData::isFictitiousEmail('ana@exemplo.com.br'));
        $this->assertTrue(FictitiousData::isFictitiousEmail('x@clinica.test'));
        $this->assertFalse(FictitiousData::isFictitiousEmail('alguem@gmail.com'));
    }

    public function test_notes_sanitizer_strips_identifiers(): void
    {
        $s = NotesSanitizer::clean('Maria Souza, CPF 123.456.789-00, fone (44) 98888-7777, maria@x.com dor no 36', 'Maria Souza');
        $this->assertStringNotContainsString('Maria', $s);
        $this->assertStringNotContainsString('123', $s);
        $this->assertStringNotContainsString('98888', $s);
        $this->assertStringNotContainsString('@', $s);
        $this->assertStringContainsString('dor no 36', $s);
    }

    public function test_evidence_validator(): void
    {
        $v = new EvidenceValidator;
        $ok = ['schema_version' => '1', 'status' => 'ok', 'summary' => 's', 'limitations' => [],
            'references' => [['id' => 'r1', 'catalog_id' => 'c1', 'kind' => 'article', 'title' => 't', 'access_url' => '/leitor/c1']],
            'items' => [['finding_ids' => ['f1'], 'section' => 'evidence', 'title' => 't', 'text' => 'x', 'reference_ids' => ['r1']]],
            'figures' => [['id' => 'g1', 'reference_id' => 'r1', 'asset_id' => 'a', 'caption' => 'c', 'locator' => 'p. 2']]];
        $this->assertSame('ok', $v->validate($ok, ['f1'])['status']);

        foreach ([
            'unknown ref' => fn ($r) => array_replace_recursive($r, ['items' => [['reference_ids' => ['r9']]]]),
            'external url' => fn ($r) => array_replace_recursive($r, ['references' => [['access_url' => 'https://evil.example']]]),
            'unknown finding' => fn ($r) => array_replace_recursive($r, ['items' => [['finding_ids' => ['f7']]]]),
            'orphan figure' => fn ($r) => array_replace_recursive($r, ['figures' => [['reference_id' => 'r5']]]),
        ] as $case => $mutate) {
            try {
                $v->validate($mutate($ok), ['f1']);
                $this->fail($case);
            } catch (EvidenceUnavailable) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
