@extends('govision.layouts.app')
@section('title', $case->title.' · Studio')
@section('body_class', 'wide studio-body')
@php
    $manifestFile = public_path('viewer/.vite/manifest.json');
    $manifest = is_file($manifestFile) ? json_decode(file_get_contents($manifestFile), true) : [];
    $entry = $manifest['src/studio.js']['file'] ?? null;
    $upper = [18, 17, 16, 15, 14, 13, 12, 11, 21, 22, 23, 24, 25, 26, 27, 28];
    $lower = [48, 47, 46, 45, 44, 43, 42, 41, 31, 32, 33, 34, 35, 36, 37, 38];
    // Sem fase selada, mostra a proposta da fase aberta (marcada como "em revisão").
    $proposal = ! $sealed && $open && $open->proposal ? $open->proposal : null;
    $problems = $memory['problems'] ?: collect($proposal['problems'] ?? [])->map(fn ($p) => $p + ['state' => 'proposal'])->all();
    $plan = $memory['plan'] ?: collect($proposal['plan_items'] ?? [])->map(fn ($i) => $i + ['state' => 'proposal'])->all();
    $byToothView = $byTooth ?: \App\Http\Controllers\GoVision\CasePhasesController::byTooth(['problems' => $problems, 'plan' => $plan]);
    $toothState = function ($t) use ($byToothView) {
        $d = $byToothView[(string) $t] ?? null;
        if (! $d) return '';
        $states = collect($d['problems'] ?? [])->pluck('state');
        return $states->contains('active') ? 'is-active' : ($states->contains('monitoring') ? 'is-monitoring' : ($states->contains('proposal') ? 'is-proposal' : ($states->isNotEmpty() ? 'is-resolved' : 'is-plan')));
    };
    $stateLabel = \App\GoVision\Phase\CaseMemory::PROBLEM_LABELS + ['proposal' => 'Proposta em revisão'];
    $planLabel = \App\GoVision\Phase\CaseMemory::PLAN_LABELS + ['proposal' => 'Proposto'];
    $priority = ['urgent' => 'Urgente', 'high' => 'Alta', 'routine' => 'Rotina', 'monitoring' => 'Acompanhar'];
    $grouped = $items->groupBy(fn ($i) => $i['phase'] ?? 0)->sortKeysDesc();
    $sel = $selected;
    $url = fn ($key = null) => route('gv.cases.studio', $key ? [$case, 'item' => $key] : $case);
    $fmtDate = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y') : 'Sem data';
    $icons = ['panoramic' => 'PAN', 'periapical' => 'PA', 'cephalometric' => 'CEF', 'intraoral_photo' => 'FOT', 'extraoral_photo' => 'FOT',
        'other' => 'IMG', 'dicom' => 'DCM', 'note' => 'NOTA', 'volume' => '3D'];
@endphp
@section('head')
    @if ($entry)<script type="module" src="{{ asset('viewer/'.$entry) }}"></script>@endif
@endsection
@section('content')
<div class="studio" id="gv-studio" data-case="{{ $case->id }}"
     data-attach-url="{{ route('gv.cases.attach', $case) }}" data-volume-url="{{ route('gv.cases.volumes.store', $case) }}"
     data-status-url="{{ route('gv.cases.studio.status', $case) }}" data-dicom="{{ $dicom ? 1 : 0 }}" data-slicer="{{ $slicer ? 1 : 0 }}">

    {{-- Cabeçalho do caso --}}
    <header class="st-head">
        <div class="st-id">
            <a class="st-back" href="{{ route('gv.patients.show', $case->patient_id) }}" title="Voltar ao paciente">‹</a>
            <div>
                <div class="st-eyebrow">GO Vision Studio · <span class="case-uid">{{ $case->uid }}</span></div>
                <h1>{{ $case->patient->name }} <span class="st-case">· {{ $case->title }}</span></h1>
            </div>
        </div>
        <div class="st-phase">
            @if ($open)
                <a class="st-chip is-open" href="{{ route('gv.cases.phases.show', [$case, $open->number]) }}">Fase {{ $open->number }} · {{ $open->statusLabel() }}</a>
            @elseif ($sealed)
                <span class="st-chip">Fase {{ $sealed->number }} selada</span>
            @else
                <span class="st-chip">Sem fases ainda</span>
            @endif
        </div>
        <div class="st-actions">
            <button type="button" class="btn st-btn-ghost" data-open-add>+ Adicionar exame</button>
            @if ($open)
                <a class="btn btn-primary" href="{{ route('gv.cases.phases.show', [$case, $open->number]) }}">Revisar fase {{ $open->number }}</a>
            @else
                <a class="btn btn-primary" href="{{ route('gv.cases.phases.create', $case) }}">Consolidar nova fase{{ $fresh->count() ? ' ('.$fresh->count().' novos)' : '' }}</a>
            @endif
        </div>
    </header>

    @if (session('status'))<div class="notice" role="status"><p>{{ session('status') }}</p></div>@endif

    {{-- Adicionar exame: arraste qualquer arquivo; o tipo é reconhecido pelo nome/extensão e confirmado aqui --}}
    <section class="st-add" data-add hidden>
        <div class="st-drop" data-drop tabindex="0">
            <strong>Arraste os arquivos aqui</strong> ou <button type="button" class="linklike" data-pick>escolha no computador</button>
            <span class="small">Fotos e radiografias (JPG, PNG, WebP){{ $dicom ? ', DICOM (.dcm)' : '' }}{{ $slicer ? ', tomografia (NRRD, NIfTI, série DICOM em .zip)' : '' }}</span>
            <input type="file" multiple hidden data-file accept=".jpg,.jpeg,.png,.webp{{ $dicom ? ',.dcm' : '' }}{{ $slicer ? ',.nrrd,.nii.gz,.gz,.zip' : '' }},.stl,.ply,.obj">
        </div>
        <table class="st-queue" data-queue hidden>
            <thead><tr><th>Arquivo</th><th>Tipo</th><th>Data do exame</th><th>Região / dentes</th><th></th></tr></thead>
            <tbody></tbody>
        </table>
        <div class="st-add-foot" data-add-foot hidden>
            <span class="small muted" data-add-msg>Confira o tipo de cada arquivo. Nada é analisado automaticamente: os novos itens entram na próxima fase.</span>
            <button type="button" class="btn" data-cancel-add>Cancelar</button>
            <button type="button" class="btn btn-primary" data-send>Adicionar ao caso</button>
        </div>
        <template data-modalities>@json(\App\Models\GoVision\Exam::MODALITIES)</template>
    </section>

    <div class="st-grid">
        {{-- Linha do tempo --}}
        <nav class="st-rail" aria-label="Linha do tempo do caso">
            <a class="st-overview {{ $sel ? '' : 'is-on' }}" href="{{ $url() }}">Visão geral do caso</a>
            @if ($fresh->count())
                <div class="st-fresh">{{ $fresh->count() }} item(ns) novo(s) fora de fase
                    <a href="{{ route('gv.cases.phases.create', $case) }}">consolidar</a></div>
            @endif
            @foreach ($grouped as $phaseNo => $group)
                <div class="st-group">
                    <div class="st-group-head">
                        @if ($phaseNo)
                            <a href="{{ route('gv.cases.phases.show', [$case, $phaseNo]) }}">Fase {{ $phaseNo }}</a>
                            <span>{{ optional($phases->firstWhere('number', $phaseNo))->statusLabel() }}</span>
                        @else
                            <span class="st-new-dot"></span> Novos · ainda sem fase
                        @endif
                    </div>
                    @foreach ($group as $it)
                        <a class="st-item {{ $sel && $sel['key'] === $it['key'] ? 'is-on' : '' }}" href="{{ $url($it['key']) }}">
                            <span class="st-ico st-ico-{{ $it['type'] }}">{{ $icons[$it['icon']] ?? 'IMG' }}</span>
                            <span class="st-item-txt"><strong>{{ $it['title'] }}</strong>
                                <span>{{ $fmtDate($it['date']) }}@if ($it['sub']) · {{ $it['sub'] }}@endif</span></span>
                        </a>
                    @endforeach
                </div>
            @endforeach
            @if ($items->isEmpty())<p class="small muted">Nenhum exame ainda. Use “Adicionar exame”.</p>@endif
        </nav>

        {{-- Palco central --}}
        <main class="st-stage">
            @if (! $sel)
                <div class="st-overview-card">
                    <div class="st-over-head"><h2>Situação do caso</h2>
                        <span class="small">{{ $memory['phase'] ? 'Memória da fase '.$memory['phase'] : ($proposal ? 'Proposta da fase '.$open->number.' aguardando sua revisão' : 'Ainda sem fase consolidada') }}</span></div>
                    <div class="odontogram st-odonto" role="img" aria-label="Odontograma">
                        @foreach ([$upper, $lower] as $row)
                            <div class="odo-row">
                                @foreach ($row as $t)
                                    <span class="odo-tooth {{ $toothState($t) }}" title="Dente {{ $t }}">{{ $t }}</span>
                                    @if ($t === 11 || $t === 41)<span class="odo-mid" aria-hidden="true"></span>@endif
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                    <div class="st-kpis">
                        <div><b>{{ collect($problems)->whereIn('state', ['active', 'proposal'])->count() }}</b><span>problemas ativos</span></div>
                        <div><b>{{ collect($plan)->whereIn('state', ['planned', 'proposal'])->count() }}</b><span>itens de plano</span></div>
                        <div><b>{{ $phases->where('status', 'sealed')->count() }}</b><span>fases seladas</span></div>
                        <div><b>{{ $items->count() }}</b><span>exames e registros</span></div>
                    </div>
                    @if ($fresh->count())
                        <div class="st-callout">
                            <div><strong>{{ $fresh->count() }} novidade(s) desde a última fase.</strong>
                                <span>Consolide para o GPT integrar as imagens e o GoIntelligence trazer as fontes.</span></div>
                            <a class="btn btn-primary" href="{{ route('gv.cases.phases.create', $case) }}">Consolidar nova fase</a>
                        </div>
                    @endif
                    @if ($items->where('type', 'exam')->count())
                        <h3 class="st-sub">Últimos exames</h3>
                        <div class="st-thumbs">
                            @foreach ($items->where('type', 'exam')->take(6) as $it)
                                <a href="{{ $url($it['key']) }}" class="st-thumb"><img src="{{ route('gv.files.original', $it['id']) }}" alt="{{ $it['title'] }}" loading="lazy"><span>{{ $it['title'] }} · {{ $fmtDate($it['date']) }}</span></a>
                            @endforeach
                        </div>
                    @endif
                </div>
            @elseif ($sel['type'] === 'exam')
                @php($e = $sel['model'])
                @php($run = $e->runs->first())
                <div class="st-tools">
                    <div class="st-tools-title"><strong>{{ $e->modalityLabel() }}</strong> · {{ $e->acquiredLabel() }}@if ($e->regionLabel()) · {{ $e->regionLabel() }}@endif</div>
                    <div class="st-tools-btns">
                        <button type="button" class="st-tool" data-zoom="in" title="Aproximar">+</button>
                        <button type="button" class="st-tool" data-zoom="out" title="Afastar">−</button>
                        <button type="button" class="st-tool" data-zoom="fit" title="Ajustar">Ajustar</button>
                        <button type="button" class="st-tool" data-invert title="Inverter tons">Inverter</button>
                        @if ($e->modality === 'cephalometric')
                            <a class="st-tool is-accent" href="{{ route('gv.cases.ceph', [$case, $e->id]) }}">Cefalometria</a>
                        @endif
                        @if ($e->isDicom())
                            <a class="st-tool is-accent" href="{{ route('gv.cases.viewer', [$case, $e->id]) }}">Medir e marcar</a>
                        @endif
                        @if ($run)
                            <a class="st-tool" href="{{ route('gv.analyses.show', $run->id) }}">Análise</a>
                        @endif
                        <a class="st-tool" href="{{ route('gv.cases.compare', [$case, 'b' => $e->id]) }}">Comparar</a>
                    </div>
                </div>
                <div class="st-canvas" data-pan>
                    <img src="{{ route('gv.files.original', $e->id) }}" alt="{{ $e->modalityLabel() }} de {{ $e->acquiredLabel() }}" data-pan-img draggable="false">
                    <span class="st-canvas-tag">{{ $sel['phase'] ? 'Fase '.$sel['phase'] : 'Novo · fora de fase' }}</span>
                </div>
                @if ($e->modality === 'cephalometric')
                    <div class="st-ceph-strip">
                        @if ($ceph)
                            <span class="st-ceph-title">Cefalometria · versão {{ $ceph->version }}</span>
                            @foreach ($ceph->measures as $k => $m)
                                <span class="st-ceph-m is-{{ $m['flag'] ?? 'normal' }}" title="{{ $m['reading'] ?? '' }} · ref. {{ $cephMeasures[$k][1] ?? '' }} ± {{ $cephMeasures[$k][2] ?? '' }}"><b>{{ $cephMeasures[$k][0] ?? $k }}</b> {{ number_format($m['value'], 1, ',', '') }}{{ $cephMeasures[$k][3] ?? '' }}</span>
                            @endforeach
                        @else
                            <span class="st-ceph-title">Sem traçado cefalométrico.</span>
                            <a href="{{ route('gv.cases.ceph', [$case, $e->id]) }}">Marcar pontos →</a>
                        @endif
                    </div>
                @endif
                @if ($e->description)<p class="st-caption">{{ $e->description }}</p>@endif
            @elseif ($sel['type'] === 'volume')
                @php($v = $sel['model'])
                <div class="st-tools">
                    <div class="st-tools-title"><strong>Tomografia · {{ $v->title }}</strong> · {{ $v->acquiredLabel() }}</div>
                    <div class="st-tools-btns">
                        <button type="button" class="st-tool" data-cam="front">Frente</button>
                        <button type="button" class="st-tool" data-cam="top">Superior</button>
                        <button type="button" class="st-tool" data-cam="side">Lateral</button>
                        <a class="st-tool is-accent" href="{{ route('gv.cases.volumes', $case) }}">Gerar superfície</a>
                    </div>
                </div>
                @php($volSurfaces = $surfaces->where('volume_id', $v->id))
                @if ($volSurfaces->isNotEmpty())
                    <div id="gv-surfaces" class="st-3d">
                        <div class="st-canvas st-canvas-3d" data-view3d></div>
                        <ul class="surf-list st-surf-list">
                            @foreach ($volSurfaces as $s)
                                <li><label><input type="checkbox" data-surface data-url="{{ route('gv.files.slicer', [$s->id, 'surface.stl']) }}">
                                    Superfície · limiar {{ number_format($s->params['lower'], 0, ',', '.') }}–{{ number_format($s->params['upper'], 0, ',', '.') }}
                                    · {{ number_format(($s->result['surface']['volume_mm3'] ?? 0) / 1000, 1, ',', '.') }} cm³</label></li>
                            @endforeach
                        </ul>
                        <p class="small muted" data-status3d></p>
                        <label class="small st-op">Opacidade <input type="range" min="10" max="100" value="100" data-opacity></label>
                    </div>
                @elseif ($v->status === 'ready')
                    <div class="st-canvas"><img src="{{ route('gv.files.volume.preview', $v->id) }}" alt="Projeção do volume"></div>
                    <p class="st-caption">Projeção axial. Gere uma superfície para ver em 3D.</p>
                @else
                    <div class="st-canvas st-empty">{{ $v->status === 'failed' ? $v->error : 'O Slicer está lendo este volume…' }}</div>
                @endif
            @elseif ($sel['type'] === 'note')
                @php($n = $sel['model'])
                <div class="st-note">
                    <div class="st-eyebrow">{{ $sel['title'] }} · {{ $fmtDate($sel['date']) }} · revisão {{ $n->revision }}</div>
                    <p>{!! nl2br(e($n->body)) !!}</p>
                    <a class="btn" href="{{ route('gv.cases.timeline', $case) }}#informacoes">Editar ou ver revisões</a>
                </div>
            @endif
        </main>

        {{-- Painel do caso --}}
        <aside class="st-panel" data-tabs>
            <div class="st-tabs" role="tablist">
                <button type="button" role="tab" class="is-on" data-tab="achados">Achados</button>
                <button type="button" role="tab" data-tab="plano">Plano</button>
                <button type="button" role="tab" data-tab="fontes">Fontes</button>
            </div>
            <div class="st-pane" data-pane="achados">
                @forelse ($problems as $p)
                    <div class="st-card">
                        <div class="st-card-head"><span class="state-chip state-{{ $p['state'] }}">{{ $stateLabel[$p['state']] ?? $p['state'] }}</span>
                            @foreach ($p['teeth'] as $t)<span class="tooth-chip">{{ $t }}</span>@endforeach</div>
                        <strong>{{ $p['title'] }}</strong>
                        @if ($p['description'])<p class="small">{{ \Illuminate\Support\Str::limit($p['description'], 220) }}</p>@endif
                        @if (! empty($p['history']))<div class="small muted">Fases: @foreach ($p['history'] as $h){{ $h['phase'] }}@if (! $loop->last), @endif @endforeach</div>@endif
                    </div>
                @empty
                    <p class="small muted">Nenhum achado consolidado. Consolide uma fase para o caso ganhar memória.</p>
                @endforelse
            </div>
            <div class="st-pane" data-pane="plano" hidden>
                @forelse ($plan as $i)
                    <div class="st-card">
                        <div class="st-card-head"><span class="st-seq">{{ $i['sequence'] }}</span>
                            <span class="state-chip">{{ $planLabel[$i['state']] ?? $i['state'] }}</span>
                            <span class="small muted">{{ $priority[$i['priority']] ?? '' }}</span></div>
                        <strong>{{ $i['procedure'] }}</strong>
                        @if (! empty($i['teeth']))<div>@foreach ($i['teeth'] as $t)<span class="tooth-chip">{{ $t }}</span>@endforeach</div>@endif
                    </div>
                @empty
                    <p class="small muted">Sem plano ainda.</p>
                @endforelse
            </div>
            <div class="st-pane" data-pane="fontes" hidden>
                @if ($evidencePhase)<p class="small muted">GoIntelligence · fase {{ $evidencePhase->number }}{{ $evidencePhase->evidence_status === 'partial' ? ' · consulta parcial' : '' }}</p>@endif
                @forelse ($references as $r)
                    <div class="st-card st-ref">
                        <strong>{{ $r['title'] }}</strong>
                        <span class="small muted">{{ \Illuminate\Support\Str::limit($r['authors'] ?? '', 80) }}</span>
                        <span class="small">{{ $r['publication'] ?? '' }} {{ $r['locator'] ?? '' }}</span>
                        @if (! empty($r['access_url']))<a class="small" href="{{ config('govision_portal.origin').$r['access_url'] }}" target="_blank" rel="noopener">Abrir no acervo ↗</a>@endif
                    </div>
                @empty
                    <p class="small muted">As fontes aparecem quando uma fase é consolidada.</p>
                @endforelse
            </div>
        </aside>
    </div>

    <footer class="st-status" data-activity>
        @forelse ($activity as $a)
            <span class="st-act is-busy"><i></i>{{ $a['label'] }}: {{ $a['state'] }}</span>
        @empty
            <span class="st-act"><i></i>Nenhum processamento em andamento</span>
        @endforelse
    </footer>
</div>
@endsection
