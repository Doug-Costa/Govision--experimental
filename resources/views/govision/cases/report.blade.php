@php
    $v = fn ($f) => route('gv.asset', $f).'?v='.substr(md5_file(resource_path('govision/'.$f)), 0, 10);
    $ev = $evidence;
    $sections = ['evidence' => 'Síntese da literatura', 'complementary_evaluation' => 'Avaliação complementar', 'treatment_context' => 'Plano de tratamento'];
    $quality = ['adequate' => 'Adequada', 'limited' => 'Limitada', 'insufficient' => 'Insuficiente', 'unknown' => 'Indeterminada'][$visual['quality']] ?? $visual['quality'];
    $laterality = ['marked' => 'Confirmada pelo marcador', 'presumed' => 'Presumida', 'unknown' => 'Indeterminada'][$visual['laterality']] ?? 'Indeterminada';
    $reportFindings = array_values(array_filter($visual['findings'] ?? [], fn ($f) => $draft || ($reviewed[$f['id']] ?? null) !== 'rejected'));
    $reviewLabel = $draft ? 'Rascunho para revisão' : 'Revisão selada · v'.$snapshot['version'];
    $categories = ['lesion' => 'Alterações dentárias e periapicais', 'position' => 'Posição, inclusão ou erupção', 'restorative' => 'Restauração, endodontia ou prótese', 'support' => 'Periodonto, seios maxilares ou ATM', 'other' => 'Outras observações'];
@endphp
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Relatório · {{ $case->title }}</title>
    <link rel="stylesheet" href="{{ $v('app.css') }}">
    <script src="{{ $v('app.js') }}" defer></script>
</head>
<body class="report">
<div class="report-toolbar no-print">
    <span class="small muted">Prévia de impressão · A4</span>
    <button class="btn btn-primary" type="button" data-print>Imprimir ou salvar PDF</button>
</div>
<main class="report-document">
    <header class="report-head">
        <div class="report-brand"><span class="brand">Dental<strong>GO</strong><span class="brand-dot"></span></span><span class="report-product">GO Vision</span></div>
        <div class="report-state {{ $draft ? 'is-draft' : 'is-sealed' }}">{{ $reviewLabel }}</div>
    </header>
    <div class="report-heading">
        <p class="report-eyebrow">Análise panorâmica · numeração FDI</p>
        <h1>Relatório radiográfico descritivo</h1>
        <p class="report-case-title">{{ $case->title }}</p>
    </div>
    <dl class="report-meta">
        <div><dt>Paciente</dt><dd>{{ $case->patient->name }}</dd></div>
        <div><dt>Exame</dt><dd>{{ $exam->created_at->format('d/m/Y') }} · panorâmica 2D</dd></div>
        <div><dt>Qualidade da imagem</dt><dd>{{ $quality }}</dd></div>
        <div><dt>Lateralidade</dt><dd>{{ $laterality }}</dd></div>
        @if ($snapshot)
            <div><dt>Responsável pela revisão</dt><dd>{{ $snapshot['reviewer']['name'] }}</dd></div>
            <div><dt>Revisão selada</dt><dd>v{{ $snapshot['version'] }} · {{ \Illuminate\Support\Carbon::parse($snapshot['sealed_at'])->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</dd></div>
        @endif
    </dl>
    <p class="report-purpose">Leitura visual assistida, sujeita a revisão profissional; não constitui diagnóstico. {{ $draft ? 'Este documento é um rascunho e contém observações ainda sujeitas à conferência.' : 'O documento apresenta a revisão selada identificada acima.' }}</p>

    <figure class="report-panorama">
        <img class="report-img" src="{{ $hasMarks ? route('gv.files.annotated', $snapshot ? [$run, 'v' => $snapshot['version']] : $run) : route('gv.files.original', $exam) }}" alt="{{ $hasMarks ? 'Panorâmica com marcações revisadas' : 'Radiografia panorâmica do exame' }}">
        <figcaption>
            <strong>{{ $hasMarks ? 'Panorâmica anotada' : 'Panorâmica original' }}</strong>
            @if ($snapshot) · exame {{ substr($snapshot['exam']['sha256'], 0, 12) }} · versão {{ $snapshot['version'] }}@endif
            @if ($draft) · somente marcações revisadas são incluídas na imagem.@endif
        </figcaption>
    </figure>
    @if ($hasMarks)
        <ul class="report-legend" aria-label="Categorias das marcações">
            <li><span class="dot cat-position"></span>Posição, inclusão ou erupção</li>
            <li><span class="dot cat-restorative"></span>Restauração, endodontia ou prótese</li>
            <li><span class="dot cat-lesion"></span>Cárie extensa, lesão apical, reabsorção ou fratura</li>
            <li><span class="dot cat-support"></span>Periodonto, seios maxilares ou ATM</li>
        </ul>
    @endif

    @if ($case->clinical_question)
        <section class="report-section report-observations">
            <h2>Observações iniciais</h2>
            <p>{{ $case->clinical_question }}</p>
        </section>
    @endif

    @if ($visual['summary'] || $visual['limitations'])
        <section class="report-section report-exam-context">
            <h2>Exame e limitações</h2>
            @if ($visual['summary'])<p>{{ $visual['summary'] }}</p>@endif
            @if ($visual['limitations'])<ul class="report-limitations">@foreach ($visual['limitations'] as $l)<li>{{ $l }}</li>@endforeach</ul>@endif
        </section>
    @endif

    @if ($visual['report'] ?? null)
        <div class="report-section report-radiology">
            @include('govision.cases._radiology_report', ['report' => $visual['report']])
        </div>
    @endif

    <section class="report-section report-findings">
        <h2>Achados {{ $draft ? 'para revisão' : 'da revisão' }} <span class="report-count">{{ count($reportFindings) }}</span></h2>
        @forelse ($reportFindings as $f)
            @php($decision = $reviewed[$f['id']] ?? null)
            <article class="report-finding" id="report-finding-{{ $f['id'] }}">
                <header class="report-finding-head">
                    <span class="report-finding-index">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                    <h3><span class="dot cat-{{ $f['category'] ?? 'other' }}"></span>{{ $f['label'] }}@if (($f['teeth'] ?? '') !== '') <span class="report-teeth">· {{ $f['teeth'] }}</span>@elseif ($f['fdi']) <span class="report-teeth">· dente {{ $f['fdi'] }}</span>@endif</h3>
                    <span class="report-decision">{{ \App\GoVision\Review::LABELS[$decision] ?? 'Não revisado' }}</span>
                </header>
                <p>{{ $f['description'] }}</p>
                <p class="report-finding-caption">{{ $categories[$f['category'] ?? 'other'] ?? $categories['other'] }} · identificador {{ $f['id'] }}</p>
            </article>
        @empty
            <p>Nenhum achado localizado incluído nesta versão.</p>
        @endforelse
    </section>

    @if ($evidenceStatus === 'unavailable')
        <section class="report-section"><h2>Plano de tratamento</h2>
            <p class="report-evidence-notice">A consulta ao acervo DentalGO não pôde ser concluída nesta análise. O plano de tratamento não está incluído neste documento.</p>
        </section>
    @elseif ($evidenceStatus === 'no_relevant_sources')
        <section class="report-section"><h2>Plano de tratamento</h2>
            <p class="report-evidence-notice">A consulta ao acervo não encontrou fontes pertinentes para os achados revisados.</p>
        </section>
    @elseif ($evidenceStatus === 'omitted_stale')
        <section class="report-section"><h2>Plano de tratamento</h2>
            <p class="report-evidence-notice">O plano disponível havia sido gerado para achados diferentes dos revisados. Por decisão do revisor, ele não foi incluído nesta versão.</p>
        </section>
    @elseif (in_array($planState ?? null, ['stale', 'unverified'], true))
        <p class="report-evidence-notice">Rascunho: este plano foi gerado para achados diferentes dos atuais. Gere o plano de novo antes de concluir.</p>
    @endif
    @if ($ev && $evidenceStatus !== 'unavailable')
        @if ($evidenceStatus === 'partial')
            <p class="report-evidence-notice">Consulta ao acervo parcialmente concluída. Confira as limitações e a cobertura das fontes antes de utilizar este conteúdo.</p>
        @endif
        @if ($ev['summary'])<section class="report-section"><h2>Síntese do acervo</h2><p>{{ $ev['summary'] }}</p></section>@endif
        @foreach ($sections as $key => $title)
            @php($items = array_filter($ev['items'], fn ($i) => $i['section'] === $key))
            @if ($items)
                <section class="report-section report-evidence-section">
                    <h2>{{ $title }}</h2>
                    @foreach ($items as $i)<div class="plan-body">{{ \App\GoVision\PlanRenderer::html($i['text'], $ev, $run) }}</div>@endforeach
                </section>
            @endif
        @endforeach
        @if ($ev['limitations'] ?? [])
            <section class="report-section report-source-limits"><h2>Limitações da consulta ao acervo</h2>
                <ul>@foreach ($ev['limitations'] as $l)<li>{{ $l }}</li>@endforeach</ul>
            </section>
        @endif
        @if ($ev['references'])
            <section class="report-section report-references"><h2>Referências</h2>
                <ol class="refs report-refs">
                    @foreach ($ev['references'] as $r)
                        @php($url = \App\GoVision\PlanRenderer::articleUrl($r['access_url']))
                        <li id="ref-{{ substr($r['id'], 1) }}">
                            <p>@if ($r['authors'] ?? ''){{ $r['authors'] }}. @endif<a href="{{ $url }}" target="_blank" rel="noopener">{{ $r['title'] }}</a>. {{ $r['publication'] ?? '' }} {{ $r['year'] ?? '' }}. {{ $r['locator'] ?? '' }}</p>
                            <a class="ref-url" href="{{ $url }}" target="_blank" rel="noopener">{{ $url }}</a>
                        </li>
                    @endforeach
                </ol>
            </section>
        @endif
    @endif
    <footer class="report-foot">
        GO Vision · demonstrador · {{ $reviewLabel }} · gerado em {{ now()->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}.
        Leitura visual assistida, sujeita a revisão profissional; não constitui diagnóstico.
    </footer>
</main>
</body>
</html>
