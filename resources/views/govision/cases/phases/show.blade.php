@extends('govision.layouts.app')
@section('title', $case->title.' · fase '.$phase->number)
@section('body_class', 'wide')
@php
    $change = ['new' => 'Novo', 'persisting' => 'Persiste', 'improved' => 'Melhorou', 'worsened' => 'Piorou', 'resolved' => 'Resolvido'];
    $certainty = ['professional' => 'registrado pelo profissional', 'descriptive' => 'descritivo, a conferir', 'indeterminate' => 'indeterminado'];
    $priority = ['urgent' => 'Urgente', 'high' => 'Alta', 'routine' => 'Rotina', 'monitoring' => 'Acompanhar'];
    $planStatus = ['proposed' => 'Proposto', 'continue' => 'Continua', 'completed' => 'Realizado', 'discontinue' => 'Descontinuar'];
    $mods = \App\Models\GoVision\Exam::MODALITIES;
    $examsById = collect($phase->inputs['exams'])->keyBy('id');
    $notesByKey = collect($phase->inputs['notes'])->keyBy('note_key');
    $basisLabel = fn ($b) => match ($b['kind']) {
        'exam' => ($mods[$examsById[(int) $b['ref']]['modality'] ?? ''] ?? 'Exame').' #'.$b['ref'],
        'note' => 'Informação: '.(\App\Models\GoVision\CaseNoteRevision::CATEGORIES[$notesByKey[$b['ref']]['category'] ?? ''] ?? 'nota'),
        'memory' => 'Memória (fase '.($phase->memory_before['phase'] ?? '?').')',
        default => '',
    };
    $ev = $phase->evidence;
    $ready = $phase->status === \App\Models\GoVision\CasePhase::READY;
    $canSeal = $ready && ! $stale && ! $memoryMoved;
    $driver = $phase->provenance['consolidation']['driver'] ?? null;
@endphp
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Fase '.$phase->number])
    <div class="page-head">
        <div><h1>Fase {{ $phase->number }} · {{ $phase->title }}</h1>
            <p class="muted">{{ $case->title }} · {{ $case->patient->name }} · <span class="case-uid">{{ $case->uid }}</span></p></div>
        <div class="actions">
            <a class="btn" href="{{ route('gv.cases.phases', $case) }}">Memória e fases</a>
            @unless ($phase->sealed() || $phase->busy())
                <form method="post" action="{{ route('gv.cases.phases.regenerate', [$case, $phase->number]) }}">@csrf<button class="btn" type="submit">Refazer consolidação</button></form>
                <form method="post" action="{{ route('gv.cases.phases.discard', [$case, $phase->number]) }}" onsubmit="return confirm('Descartar o rascunho desta fase?')">@csrf<button class="btn" type="submit">Descartar</button></form>
            @endunless
        </div>
    </div>
    @if (session('status'))<div class="notice" role="status"><p>{{ session('status') }}</p></div>@endif
    @if ($errors->any())<div class="notice warn" role="alert">@foreach ($errors->all() as $err)<p>{{ $err }}</p>@endforeach</div>@endif

    @if ($phase->busy())
        <div class="card phase-progress" data-phase-poll="{{ route('gv.cases.phases.status', [$case, $phase->number]) }}" role="status">
            <div class="steps-inline">
                <span class="{{ $phase->status === \App\Models\GoVision\CasePhase::CONSOLIDATING ? 'is-now' : 'is-done' }}">1. Integrando exames, achados e informações (GPT)</span>
                <span class="{{ $phase->status === \App\Models\GoVision\CasePhase::SEARCHING ? 'is-now' : '' }}">2. Buscando fontes no acervo (GoIntelligence)</span>
                <span>3. Revisão profissional</span>
            </div>
            <p class="muted small">Pode levar alguns minutos. Você pode sair desta página: o trabalho continua e o estado fica guardado.</p>
        </div>
    @elseif ($phase->status === \App\Models\GoVision\CasePhase::FAILED)
        <div class="notice warn" role="alert"><p>A {{ $phase->failed_stage === 'evidence' ? 'busca no acervo' : 'integração dos exames' }} foi interrompida. Nada foi gravado na memória.</p>
            <div class="inline">
                @if ($phase->failed_stage === 'evidence')
                    <form method="post" action="{{ route('gv.cases.phases.retry', [$case, $phase->number]) }}">@csrf<button class="btn btn-sm btn-primary" type="submit">Tentar somente a busca</button></form>
                @endif
                <form method="post" action="{{ route('gv.cases.phases.regenerate', [$case, $phase->number]) }}">@csrf<button class="btn btn-sm" type="submit">Refazer consolidação</button></form>
            </div></div>
    @elseif ($phase->sealed())
        <p class="muted small">Selada por {{ $phase->sealed_by_name }} em {{ $phase->sealed_at->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}. Esta fase não muda mais; a fase seguinte parte desta memória.</p>
    @endif
    @if ($ready && $stale)
        <div class="notice warn" role="status"><p><strong>Consolidação desatualizada.</strong> Exames, achados ou informações escolhidos mudaram depois da consolidação. Refaça antes de selar.</p></div>
    @elseif ($ready && $memoryMoved)
        <div class="notice warn" role="status"><p><strong>Memória mudou.</strong> Outra fase foi selada depois que esta começou. Refaça a consolidação para partir da memória atual.</p></div>
    @endif

    <div class="phase-layout">
        <div class="phase-main">
            @if ($proposal)
                <section class="card">
                    <div class="card-head"><h2 class="card-title">Síntese integrada</h2>
                        @if ($driver === 'fake')<span class="pill pill-warn small">Simulação</span>@endif</div>
                    <p>{{ $proposal['summary'] }}</p>
                    @if ($proposal['evolution'])<h3 class="section-title">Evolução em relação à fase anterior</h3><p>{{ $proposal['evolution'] }}</p>@endif
                </section>

                <form method="post" action="{{ route('gv.cases.phases.seal', [$case, $phase->number]) }}" id="seal-form">@csrf
                    <input type="hidden" name="input_hash" value="{{ $phase->input_hash }}">
                    <section class="card">
                        <div class="card-head"><h2 class="card-title">Problemas desta fase ({{ count($proposal['problems']) }})</h2>
                            @if ($canSeal)<span class="muted small">Desmarque o que não deve entrar na memória</span>@endif</div>
                        @forelse ($proposal['problems'] as $p)
                            <div class="phase-problem">
                                <label class="mem-head">
                                    @if ($canSeal)<input type="checkbox" name="problems[]" value="{{ $p['key'] }}" checked>@endif
                                    <span class="state-chip change-{{ $p['status'] }}">{{ $change[$p['status']] }}</span>
                                    <strong>{{ $p['title'] }}</strong>
                                    @foreach ($p['teeth'] as $t)<span class="tooth-chip">{{ $t }}</span>@endforeach
                                </label>
                                @if ($p['description'])<p class="small">{{ $p['description'] }}</p>@endif
                                <p class="muted small">Certeza: {{ $certainty[$p['certainty']] ?? $p['certainty'] }} ·
                                    Base: @forelse ($p['basis'] as $b){{ $basisLabel($b) }}{{ $loop->last ? '' : ', ' }}@empty<span class="error">sem base identificada nas entradas</span>@endforelse
                                    @if (isset($memoryBefore[$p['key']])) · na memória desde a fase {{ $memoryBefore[$p['key']]['since_phase'] }}@endif</p>
                                @foreach ($evidenceByProblem[$p['key']] ?? [] as $item)
                                    <details class="phase-evidence"><summary class="small">Acervo: {{ $item['title'] ?? 'síntese' }}</summary>
                                        <div class="plan-body small">{{ $item['text'] }}</div></details>
                                @endforeach
                            </div>
                        @empty
                            <p class="empty">Nenhum problema identificado nas entradas desta fase.</p>
                        @endforelse
                    </section>

                    @if ($proposal['image_observations'])
                        <section class="card">
                            <h2 class="card-title">Leitura das imagens sem achados revisados</h2>
                            <p class="muted small">Observações do modelo a conferir na imagem; não entram na memória como problema por si só.</p>
                            @foreach ($proposal['image_observations'] as $o)
                                @php($ex = $examsById[$o['exam_id']] ?? null)
                                <div class="row"><div>
                                    <a href="{{ route('gv.files.original', $o['exam_id']) }}" target="_blank" rel="noopener"><strong>{{ $mods[$ex['modality'] ?? ''] ?? 'Exame' }} #{{ $o['exam_id'] }}</strong></a>
                                    @foreach ($o['teeth'] as $t)<span class="tooth-chip">{{ $t }}</span>@endforeach
                                    <span class="muted small">· {{ $certainty[$o['certainty']] }}</span>
                                    <p class="small">{{ $o['observation'] }}</p></div></div>
                            @endforeach
                        </section>
                    @endif

                    <section class="card">
                        <div class="card-head"><h2 class="card-title">Plano proposto</h2>
                            @if ($canSeal)<span class="muted small">Desmarque o que não aprova</span>@endif</div>
                        @forelse ($proposal['plan_items'] as $i)
                            <label class="plan-row">
                                @if ($canSeal)<input type="checkbox" name="plan[]" value="{{ $i['key'] }}" checked>@endif
                                <span class="plan-seq">{{ $i['sequence'] }}</span>
                                <span><strong>{{ $i['procedure'] }}</strong>
                                    @foreach ($i['teeth'] as $t)<span class="tooth-chip">{{ $t }}</span>@endforeach
                                    <span class="muted small d-block">{{ $planStatus[$i['status']] }} · prioridade {{ mb_strtolower($priority[$i['priority']]) }}
                                        @if ($i['problem_keys']) · para: {{ collect($i['problem_keys'])->map(fn ($k) => $problemsByKey[$k]['title'] ?? $k)->implode('; ') }}@endif</span>
                                    @if ($i['rationale'])<span class="small d-block">{{ $i['rationale'] }}</span>@endif</span>
                            </label>
                        @empty
                            <p class="empty">Sem itens de plano propostos.</p>
                        @endforelse
                    </section>

                    @if ($canSeal)
                        <div class="card seal-bar">
                            <p class="small">Ao selar, os itens marcados atualizam a memória do caso. A fase fica imutável; a anterior continua disponível.</p>
                            <button class="btn btn-primary" type="submit">Selar fase {{ $phase->number }}</button>
                        </div>
                    @endif
                </form>

                @if ($ev && $ev['references'])
                    <section class="card">
                        <h2 class="card-title">Fontes do acervo DentalGO</h2>
                        @if ($phase->evidence_status === 'partial')<p class="muted small">Consulta parcialmente concluída: confira a cobertura antes de usar.</p>@endif
                        <ol class="refs">@foreach ($ev['references'] as $ref)
                            <li><a href="{{ \App\GoVision\PlanRenderer::articleUrl($ref['access_url']) }}" target="_blank" rel="noopener">{{ $ref['title'] }} ↗</a>
                                <span class="muted small">{{ $ref['authors'] ?? '' }} {{ $ref['publication'] ?? '' }} {{ $ref['year'] ?? '' }}</span></li>
                        @endforeach</ol>
                    </section>
                @elseif ($ready && $phase->evidence_status === 'unavailable')
                    <div class="notice"><p>A busca no acervo não pôde ser concluída. A proposta acima continua disponível.</p>
                        <form method="post" action="{{ route('gv.cases.phases.retry', [$case, $phase->number]) }}">@csrf<button class="btn btn-sm" type="submit">Tentar somente a busca</button></form></div>
                @endif

                @if ($proposal['limitations'] || $proposal['missing_information'])
                    <section class="card grid-2">
                        <div><h2 class="card-title">Limitações</h2><ul class="small">@foreach ($proposal['limitations'] as $l)<li>{{ $l }}</li>@endforeach</ul></div>
                        <div><h2 class="card-title">Falta para decidir</h2><ul class="small">@forelse ($proposal['missing_information'] as $l)<li>{{ $l }}</li>@empty<li class="muted">Nada apontado.</li>@endforelse</ul></div>
                    </section>
                @endif
            @endif
        </div>

        <aside class="phase-rail">
            <h2 class="card-title">Entradas desta fase</h2>
            @if ($phase->inputs['question'])<p class="small"><strong>Pergunta:</strong> {{ $phase->inputs['question'] }}</p>@endif
            <p class="small muted">{{ $phase->inputs['previous'] ? 'Parte da memória selada na fase '.$phase->inputs['previous']['number'] : 'Primeira fase: sem memória anterior' }}</p>
            <ul class="input-list">
                @foreach ($phase->inputs['exams'] as $e)
                    <li><a href="{{ route('gv.files.original', $e['id']) }}" target="_blank" rel="noopener"><img class="pick-thumb" src="{{ route('gv.files.original', $e['id']) }}" alt="" loading="lazy"></a>
                        <span class="small"><strong>{{ $mods[$e['modality']] ?? $e['modality'] }} #{{ $e['id'] }}</strong><br>
                            <span class="muted">{{ $e['acquired_on'] ? \Illuminate\Support\Carbon::parse($e['acquired_on'])->format('d/m/Y') : 'Data não informada' }}
                                · {{ $e['analysis'] ? count($e['analysis']['findings']).' achado(s) revisado(s)' : 'leitura pela IA' }}</span></span></li>
                @endforeach
                @foreach ($phase->inputs['notes'] as $n)
                    <li class="small"><strong>{{ \App\Models\GoVision\CaseNoteRevision::CATEGORIES[$n['category']] ?? $n['category'] }}</strong>
                        <span class="muted">rev. {{ $n['revision'] }}{{ $n['noted_on'] ? ' · '.\Illuminate\Support\Carbon::parse($n['noted_on'])->format('d/m/Y') : '' }}</span></li>
                @endforeach
            </ul>
            <p class="muted small mono" title="Hash das entradas clínicas desta fase">{{ substr($phase->input_hash, 0, 16) }}…</p>
            @if ($phase->provenance['consolidation'] ?? null)
                <p class="muted small">Integração: {{ $phase->provenance['consolidation']['driver'] }}{{ isset($phase->provenance['consolidation']['model']) ? ' · '.$phase->provenance['consolidation']['model'] : '' }}
                    @if (isset($phase->provenance['evidence'])) · acervo: {{ $phase->provenance['evidence']['driver'] }}@endif</p>
            @endif
        </aside>
    </div>
@endsection
