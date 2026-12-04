<?php

namespace Tests\Feature\GoVision;

use App\GoVision\Auth\AuthFailed;
use App\GoVision\Auth\CoreAuthenticator;
use App\GoVision\Evidence\EvidenceUnavailable;
use App\GoVision\Evidence\EvidenceValidator;
use App\GoVision\Evidence\V6EvidenceConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntegrationsTest extends TestCase
{
    use RefreshDatabase;

    private ?string $gateKey = null;

    protected function tearDown(): void
    {
        if ($this->gateKey) {
            @unlink($this->gateKey);
        }
        parent::tearDown();
    }

    private function core(array $profile, int $signIn = 200, int $me = 200): void
    {
        $this->gateKey ??= tempnam(sys_get_temp_dir(), 'gvg');
        file_put_contents($this->gateKey, str_repeat('g', 40)."\n");
        config(['govision.auth.core_url' => 'http://gate.test', 'govision.auth.gate_key_file' => $this->gateKey]);
        Http::swap(new Factory);
        Http::fake([
            'gate.test/sessions/sign-in' => Http::response($signIn === 200 ? ['token' => 'tok'] : ['message' => 'x', 'code' => 'wrongPassword'], $signIn),
            'gate.test/account/current-user' => Http::response($profile, $me),
            'gate.test/sessions/sign-out' => Http::response('', 204),
        ]);
    }

    public function test_core_login_admits_admin_keeps_token_server_side_and_uses_gate_key(): void
    {
        $this->core(['id' => 42, 'fullName' => 'Ana Admin', 'admin' => true]);
        $session = [];
        $v = (new CoreAuthenticator)->attempt('a@b.c', 'pw', $session);
        $this->assertSame(42, $v->id);
        $this->assertSame('Ana Admin', $v->name);
        $this->assertSame(['core_token' => 'tok'], $session);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://gate.test/sessions/sign-in' && $r->isJson()
            && $r->data() === ['email' => 'a@b.c', 'password' => 'pw'] && $r->hasHeader('X-GoVision-Gate', str_repeat('g', 40)));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/sessions/sign-out'));

        (new CoreAuthenticator)->signOut($session);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/sessions/sign-out') && $r->hasHeader('Authorization', 'Bearer tok'));
    }

    public function test_core_login_rejects_non_admin_and_wrong_password(): void
    {
        foreach ([['admin' => false], ['admin' => 'true'], []] as $extra) {
            $this->core(['id' => 7, 'fullName' => 'X'] + $extra);
            $session = [];
            try {
                (new CoreAuthenticator)->attempt('a@b.c', 'pw', $session);
                $this->fail('admin não verdadeiro entrou');
            } catch (AuthFailed $e) {
                $this->assertSame('forbidden', $e->reason);
                $this->assertSame([], $session);
                // Token de quem não é admin é encerrado na hora.
                Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/sessions/sign-out'));
            }
        }
        $this->core(['id' => 7, 'admin' => true], 400);
        $session = [];
        try {
            (new CoreAuthenticator)->attempt('a@b.c', 'bad', $session);
            $this->fail();
        } catch (AuthFailed $e) {
            $this->assertSame('invalid', $e->reason);
        }
    }

    public function test_core_login_unavailable_without_gate_key_or_on_gate_refusal(): void
    {
        $this->core(['id' => 1, 'admin' => true]);
        config(['govision.auth.gate_key_file' => '/nao/existe']);
        $session = [];
        try {
            (new CoreAuthenticator)->attempt('a@b.c', 'pw', $session);
            $this->fail();
        } catch (AuthFailed $e) {
            $this->assertSame('unavailable', $e->reason);
        }
        $this->core(['id' => 1, 'admin' => true]);
        Http::swap(new Factory);
        Http::fake(['gate.test/*' => Http::response('', 403)]);
        $this->expectExceptionObject(new AuthFailed('unavailable'));
        (new CoreAuthenticator)->attempt('a@b.c', 'pw', $session);
    }

    public function test_core_login_respects_optional_id_list(): void
    {
        config(['govision.auth.allowed_person_ids' => [1, 2]]);
        $this->core(['id' => 42, 'fullName' => 'Ana', 'admin' => true]);
        $this->expectExceptionObject(new AuthFailed('forbidden'));
        $session = [];
        (new CoreAuthenticator)->attempt('a@b.c', 'pw', $session);
    }

    public function test_middleware_rechecks_admin_before_writes_and_ends_session_when_revoked(): void
    {
        config(['govision.auth.driver' => 'core']);
        $this->app->forgetInstance(\App\GoVision\Auth\Authenticator::class);
        $this->core(['id' => 42, 'fullName' => 'Ana', 'admin' => true]);
        $withSession = $this->withSession([
            'govision.user' => ['id' => 42, 'name' => 'Ana'],
            'govision.provider' => ['core_token' => 'tok'],
            'govision.checked_at' => time(),
        ]);
        // Leitura recente: não consulta o Core.
        $withSession->get(route('gv.patients.index'))->assertOk();
        Http::assertNothingSent();

        // Escrita: reconfere; admin revogado encerra a sessão.
        $this->core(['id' => 42, 'fullName' => 'Ana', 'admin' => false]);
        $this->post(route('gv.patients.store'), ['name' => 'X'])->assertRedirect(route('gv.login'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/account/current-user') && $r->hasHeader('Authorization', 'Bearer tok'));
        $this->get(route('gv.patients.index'))->assertRedirect(route('gv.login'));
    }

    public function test_middleware_offline_grace_is_limited(): void
    {
        config(['govision.auth.driver' => 'core', 'govision.auth.offline_grace_seconds' => 900]);
        $this->core(['id' => 42, 'admin' => true]);
        Http::swap(new Factory);
        Http::fake(['gate.test/*' => Http::response('', 503)]);
        $session = ['govision.user' => ['id' => 42, 'name' => 'Ana'], 'govision.provider' => ['core_token' => 'tok']];
        // Core fora do ar, conferência recente vencida do recheck mas dentro da tolerância: leitura segue.
        $this->withSession($session + ['govision.checked_at' => time() - 120])->get(route('gv.patients.index'))->assertOk();
        // Passou da tolerância: sessão encerra com mensagem de indisponibilidade (não "senha errada").
        $this->withSession($session + ['govision.checked_at' => time() - 1200])->get(route('gv.patients.index'))
            ->assertRedirect(route('gv.login'))->assertSessionHasErrors('email');
    }

    private function source(int $article, array $extra = []): array
    {
        return $extra + [
            'article_id' => (string) $article, 'product_id' => '9', 'title' => 'Artigo '.$article,
            'authors' => ['Silva A', 'Souza B'], 'journal' => 'Revista X',
            'link' => 'https://dentalgo.com.br/artigo/9/'.$article.'/titulo',
            'passages' => [['page_start' => 3, 'page_end' => 4]],
        ];
    }

    public function test_v6_plan_maps_real_ids_keeps_phases_and_drops_invalid_sources(): void
    {
        $answer = ['status' => 'ok', 'answer' => "### Fase 1 · Exames\n**Periapical** do 36 [1](https://dentalgo.com.br/artigo/9/100/t). Ver [este](https://x.test/a).\n### Fase 2 · Tratamento\nEndodontia ou exodontia [2, 3].", 'sources' => [
            $this->source(100),
            $this->source(200, ['link' => 'https://evil.example/artigo/9/200/x']), // fora do domínio
            $this->source(300),
            $this->source(400, ['title' => '-']),                                // sem título
        ]];
        $ev = V6EvidenceConnector::assemblePlan(['f1', 'f2'], $answer, ['dentalgo.com.br']);

        $this->assertSame('ok', $ev['status']);
        $this->assertSame(['9/100', '9/300'], array_column($ev['references'], 'catalog_id'));
        $this->assertSame('/artigo/9/100/titulo', $ev['references'][0]['access_url']);
        $this->assertSame('p. 3–4', $ev['references'][0]['locator']);
        $item = $ev['items'][0];
        $this->assertSame('treatment_context', $item['section']);
        $this->assertSame(['f1', 'f2'], $item['finding_ids']);
        $this->assertSame("### Fase 1 · Exames\n**Periapical** do 36 [1]. Ver este.\n\n### Fase 2 · Tratamento\nEndodontia ou exodontia [2].", $item['text']);
        $this->assertSame(['r1', 'r2'], $item['reference_ids']);
        (new EvidenceValidator)->validate($ev, ['f1', 'f2']);
    }

    public function test_v6_plan_keeps_verified_figures_and_renders_safe_html(): void
    {
        $h = str_repeat('a', 64);
        $answer = ['status' => 'ok', 'sources' => [$this->source(100), $this->source(300)], 'answer' => "## 1. Sumário\n- Item <script>x</script> [1] [f1]\n\n"
            ."![Figura 3: Panorâmica final](/gointelligence/figures/9/300/{$h}.png)\nArtigo de origem: https://dentalgo.com.br/artigo/9/300/t\nEstágio: final. artigo de origem\nVer [link removido: nao consta] ok.\n"
            ."![externa](https://evil.example/x.png)\n![Figura 9: sem fonte](/gointelligence/figures/9/777/{$h}.png)\n\n| Fase | Conduta |\n|---|---|\n| 1 | Exame [1] |"];
        $ev = V6EvidenceConnector::assemblePlan(['f1'], $answer, ['dentalgo.com.br'], ['f1' => '46']);
        (new EvidenceValidator)->validate($ev, ['f1']);

        // Figura do artigo 300 entra (e o artigo passa a ser citado); externa e sem fonte saem.
        $this->assertCount(1, $ev['figures']);
        $this->assertSame(['id' => 'g1', 'reference_id' => 'r2', 'asset_id' => '300/'.$h, 'caption' => 'Figura 3: Panorâmica final'], $ev['figures'][0]);
        $this->assertSame(['9/100', '9/300'], array_column($ev['references'], 'catalog_id'));
        $text = $ev['items'][0]['text'];
        $this->assertStringContainsString('[[figura:1]]', $text);
        $this->assertStringNotContainsString('evil', $text);
        $this->assertStringNotContainsString('rtigo de origem', $text);
        $this->assertStringNotContainsString('link removido', $text);
        $this->assertStringNotContainsString('Figura 9', $text);

        $run = (new \App\Models\GoVision\AnalysisRun)->forceFill(['id' => 5]);
        $html = (string) \App\GoVision\PlanRenderer::html($text, $ev, $run);
        $this->assertStringContainsString('<h3 class="plan-h">1. Sumário</h3>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('<sup class="cite">[<a href="#ref-1"', $html);
        $this->assertStringContainsString('<span class="plan-finding">achado 46</span>', $html);
        $this->assertStringContainsString('/arquivos/analises/5/figuras/'.$h, $html);
        $this->assertStringContainsString('Fonte <a href="#ref-2">[2]</a>', $html);
        $this->assertStringContainsString('<table class="plan-table">', $html);
        $this->assertStringNotContainsString('|---|', $html);
    }

    public function test_v6_figure_download_accepts_only_png(): void
    {
        $key = tempnam(sys_get_temp_dir(), 'gvk');
        file_put_contents($key, "segredo-v6\n");
        config(['govision.evidence.key_file' => $key, 'govision.evidence.v6_url' => 'http://v6.test']);
        $h = str_repeat('b', 64);
        $png = "\x89PNG\r\n\x1a\n".str_repeat('x', 20);
        Http::fake(['v6.test/govision/figure/300/'.$h.'.png' => Http::response($png), 'v6.test/*' => Http::response('<html>', 200)]);
        $c = new V6EvidenceConnector;
        $this->assertSame($png, $c->figure('300/'.$h));
        $this->assertNull($c->figure('301/'.$h));
        $this->assertNull($c->figure('../300/'.$h));
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-GoVision-Key', 'segredo-v6'));
        @unlink($key);
    }

    public function test_v6_plan_without_valid_sources_is_not_relevant(): void
    {
        $none = V6EvidenceConnector::assemblePlan(['f1'], ['status' => 'ok', 'answer' => 'Plano sem fontes.', 'sources' => []], ['dentalgo.com.br']);
        $this->assertSame('no_relevant_sources', $none['status']);
        $this->assertSame([], $none['references']);
    }

    public function test_v6_search_contract_context_errors_and_citations(): void
    {
        $key = tempnam(sys_get_temp_dir(), 'gvk');
        file_put_contents($key, "segredo-v6\n");
        config(['govision.evidence.key_file' => $key, 'govision.evidence.v6_url' => 'http://v6.test']);
        Http::fake(['v6.test/govision/treatment-plan' => Http::response(['schema_version' => '1', 'status' => 'ok', 'answer' => 'Plano [1].', 'sources' => [$this->source(5)]])]);

        $request = [
            'analysis_ref' => str_repeat('a', 64),
            'quality' => 'limited', 'laterality' => 'presumed', 'limitations' => ['Côndilos fora do campo.'], 'reviewed' => true,
            'clinical_question' => 'dor no 36',
            'findings' => [
                ['id' => 'f1', 'fdi' => '36', 'teeth' => '36', 'category' => 'lesion', 'label' => 'Lesão periapical', 'description' => 'Radiolucidez apical.',
                    'certainty' => 'indeterminate', 'review_question' => 'Conferir periapical.', 'review_status' => 'accepted'],
                ['id' => 'f2', 'fdi' => '48', 'label' => 'Rejeitado', 'review_status' => 'rejected'],
            ],
        ];
        $ev = (new V6EvidenceConnector)->search($request, 1);
        $this->assertSame('ok', $ev['status']);
        Http::assertSent(function (Request $r) {
            $body = $r->data();

            // G07/G08: contexto completo; achado rejeitado não vai para o plano.
            return $r->hasHeader('X-GoVision-Key', 'segredo-v6') && $r->url() === 'http://v6.test/govision/treatment-plan'
                && $body['quality'] === 'limited' && $body['laterality'] === 'presumed' && $body['limitations'] === ['Côndilos fora do campo.']
                && $body['reviewed'] === true && $body['omitted'] === 0 && $body['request_id'] === str_repeat('a', 32)
                && count($body['findings']) === 1 && $body['findings'][0]['review_question'] === 'Conferir periapical.'
                && $body['findings'][0]['category'] === 'lesion' && $body['clinical_question'] === 'dor no 36';
        });

        // G09: erro do GoIntelligence vira "indisponível", nunca "sem fontes".
        foreach ([['status' => 'error', 'error_code' => 'error_answer'], ['status' => 'ok_but_unknown']] as $resp) {
            Http::swap(new Factory);
            Http::fake(['v6.test/govision/treatment-plan' => Http::response($resp)]);
            try {
                (new V6EvidenceConnector)->search($request, 1);
                $this->fail('erro virou resultado');
            } catch (EvidenceUnavailable) {
                $this->addToAssertionCount(1);
            }
        }
        Http::swap(new Factory);
        Http::fake(['v6.test/govision/treatment-plan' => Http::response(['status' => 'no_sources', 'answer' => '', 'sources' => []])]);
        $this->assertSame('no_relevant_sources', (new V6EvidenceConnector)->search($request, 1)['status']);

        // G12: citação a fonte descartada fica marcada; lista só com fontes citadas; [f1] vira o dente.
        Http::swap(new Factory);
        Http::fake(['v6.test/govision/treatment-plan' => Http::response(['status' => 'ok', 'warnings' => [],
            'answer' => "Periapical em [F1] [1]. Conduta sem base [2]. Outra [3].",
            'sources' => [$this->source(1), $this->source(2, ['link' => 'https://evil.example/artigo/9/2/x']), $this->source(3), $this->source(4)]])]);
        $plan = (new V6EvidenceConnector)->search($request, 1);
        $this->assertSame('Periapical em (achado 36) [1]. Conduta sem base [fonte não verificada]. Outra [2].', $plan['items'][0]['text']);
        $this->assertSame(['9/1', '9/3'], array_column($plan['references'], 'catalog_id'));
        $this->assertSame(['f1'], $plan['items'][0]['finding_ids']);
        $this->assertSame('partial', $plan['status']);
        (new EvidenceValidator)->validate($plan, ['f1', 'f2']);

        // Sem achados: plano geral a partir do resumo, sem ligar a achado inexistente.
        Http::swap(new Factory);
        Http::fake(['v6.test/govision/treatment-plan' => Http::response(['schema_version' => '1', 'status' => 'ok', 'answer' => 'Controle [1].', 'sources' => [$this->source(6)]])]);
        $general = (new V6EvidenceConnector)->search(['findings' => [], 'summary' => 'Arcadas visíveis.', 'limitations' => ['Côndilos fora do campo.']], 1);
        $this->assertSame([], $general['items'][0]['finding_ids']);
        (new EvidenceValidator)->validate($general, []);
        Http::assertSent(fn (Request $r) => $r->data()['findings'][0]['id'] === 'geral' && $r->data()['limitations'] === ['Côndilos fora do campo.']);
        $this->assertSame([], (new V6EvidenceConnector)->search(['findings' => [], 'summary' => ''], 1)['items']);

        Http::swap(new Factory);
        Http::fake(['v6.test/govision/treatment-plan' => Http::response(['status' => 'error'])]);
        $this->expectException(EvidenceUnavailable::class);
        try {
            (new V6EvidenceConnector)->search($request, 1);
        } finally {
            unlink($key);
        }
    }
}
