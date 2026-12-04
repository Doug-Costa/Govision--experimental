@extends('govision.layouts.app')
@section('title', $case->title.' · fases do caso')
@section('body_class', 'wide')
@php
    $upper = [18, 17, 16, 15, 14, 13, 12, 11, 21, 22, 23, 24, 25, 26, 27, 28];
    $lower = [48, 47, 46, 45, 44, 43, 42, 41, 31, 32, 33, 34, 35, 36, 37, 38];
    $toothState = function ($t) use ($byTooth) {
        $d = $byTooth[(string) $t] ?? null;
        if (! $d) return '';
        $states = collect($d['problems'] ?? [])->pluck('state');
        return $states->contains('active') ? 'is-active' : ($states->contains('monitoring') ? 'is-monitoring' : ($states->isNotEmpty() ? 'is-resolved' : 'is-plan'));
    };
    $priority = ['urgent' => 'Urgente', 'high' => 'Alta', 'routine' => 'Rotina', 'monitoring' => 'Acompanhar'];
    $change = ['new' => 'Novo', 'persisting' => 'Persiste', 'improved' => 'Melhorou', 'worsened' => 'Piorou', 'resolved' => 'Resolvido'];
@endphp
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Fases do caso'])
    <div class="page-head">
        <div><h1>{{ $case->title }}</h1>
            <p class="muted">{{ $case->patient->name }} · <span class="case-uid" title="Identificador próprio do caso">{{ $case->uid }}</span>
                · {{ $phases->where('status', 'sealed')->count() }} {{ $phases->where('status', 'sealed')->count() === 1 ? 'fase selada' : 'fases seladas' }}</p></div>
        <div class="actions">
            <a class="btn" href="{{ route('gv.cases.studio', $case) }}">Studio do caso</a>
            <a class="btn" href="{{ route('gv.cases.timeline', $case) }}">Exames, notas e linha do tempo</a>
            <a class="btn" href="{{ route('gv.cases.volumes', $case) }}">Volumes 3D</a>
            @if ($open)
                <a class="btn btn-primary" href="{{ route('gv.cases.phases.show', [$case, $open->number]) }}">Continuar fase {{ $open->number }}</a>
            @else
                <a class="btn btn-primary" href="{{ route('gv.cases.phases.create', $case) }}">Nova fase</a>
            @endif
        </div>
    </div>
    @if (session('status'))<div class="notice" role="status"><p>{{ session('status') }}</p></div>@endif
    @if ($errors->any())<div class="notice warn" role="alert">@foreach ($errors->all() as $err)<p>{{ $err }}</p>@endforeach</div>@endif

    <div class="phase-layout">
        <div class="phase-main">
            <section class="card">
                <div class="card-head"><h2 class="card-title">Memória do caso</h2>
                    <span class="muted small">{{ $memory['phase'] ? 'Atualizada na fase '.$memory['phase'] : 'Vazia até a primeira fase selada' }}</span></div>
                <div class="odontogram" role="img" aria-label="Odontograma com problemas e plano por dente">
                    @foreach ([$upper, $lower] as $row)
                        <div class="odo-row">
                            @foreach ($row as $t)
                                @php($st = $toothState($t))
                                <a class="odo-tooth {{ $st }}" href="{{ $st ? '#dente-'.$t : '#' }}" @if (! $st) aria-disabled="true" tabindex="-1" @endif title="Dente {{ $t }}">{{ $t }}</a>
                                @if ($t === 11 || $t === 41)<span class="odo-mid" aria-hidden="true"></span>@endif
                            @endforeach
                        </div>
                    @endforeach
                    <div class="odo-legend small muted">
                        <span><i class="odo-key is-active"></i>Problema ativo</span><span><i class="odo-key is-monitoring"></i>Em acompanhamento</span>
                        <span><i class="odo-key is-resolved"></i>Resolvido</span><span><i class="odo-key is-plan"></i>Só plano</span>
                    </div>
                </div>

                <h3 class="section-title">Problemas</h3>
                @php($anchored = [])
                @forelse ($memory['problems'] as $p)
                    @php($anchors = array_diff($p['teeth'], $anchored))
                    @php($anchored = array_merge($anchored, $anchors))
                    <div class="mem-problem">
                        @foreach ($anchors as $t)<span id="dente-{{ $t }}" class="anchor"></span>@endforeach
                        <div class="mem-head">
                            <span class="state-chip state-{{ $p['state'] }}">{{ \App\GoVision\Phase\CaseMemory::PROBLEM_LABELS[$p['state']] ?? $p['state'] }}</span>
                            <strong>{{ $p['title'] }}</strong>
                            @foreach ($p['teeth'] as $t)<span class="tooth-chip">{{ $t }}</span>@endforeach
                        </div>
                        @if ($p['description'])<p class="small">{{ $p['description'] }}</p>@endif
                        <ol class="mem-history small" aria-label="História do problema">
                            @foreach ($p['history'] as $h)
                                <li><a href="{{ route('gv.cases.phases.show', [$case, $h['phase']]) }}">Fase {{ $h['phase'] }}</a> · {{ $change[$h['change']] ?? $h['change'] }}</li>
                            @endforeach
                        </ol>
                    </div>
                @empty
                    <p class="empty">Nenhum problema registrado ainda.</p>
                @endforelse
            </section>

            <section class="card">
                <h2 class="card-title">Plano de tratamento atual</h2>
                @forelse ($memory['plan'] as $i)
                    <div class="plan-row state-row-{{ $i['state'] }}">
                        <span class="plan-seq">{{ $i['sequence'] }}</span>
                        <div>
                            <strong>{{ $i['procedure'] }}</strong>
                            @foreach ($i['teeth'] as $t)<span class="tooth-chip">{{ $t }}</span>@endforeach
                            <div class="muted small">{{ \App\GoVision\Phase\CaseMemory::PLAN_LABELS[$i['state']] ?? $i['state'] }} · prioridade {{ mb_strtolower($priority[$i['priority']] ?? $i['priority']) }} · desde a fase {{ $i['since_phase'] }}</div>
                            @if ($i['rationale'])<p class="small">{{ $i['rationale'] }}</p>@endif
                        </div>
                    </div>
                @empty
                    <p class="empty">Sem itens de plano selados.</p>
                @endforelse
            </section>
        </div>

        <aside class="phase-rail" aria-label="Fases do caso">
            <h2 class="card-title">Fases</h2>
            <ol class="rail">
                @forelse ($phases->sortByDesc('number') as $ph)
                    <li class="rail-item {{ $ph->sealed() ? 'is-sealed' : 'is-open' }}">
                        <a href="{{ route('gv.cases.phases.show', [$case, $ph->number]) }}">
                            <span class="rail-num">{{ $ph->number }}</span>
                            <span><strong>{{ $ph->title }}</strong>
                                <span class="muted small d-block">{{ $ph->statusLabel() }} · {{ ($ph->sealed_at ?? $ph->created_at)->timezone('America/Sao_Paulo')->format('d/m/Y') }}</span>
                                <span class="muted small d-block">{{ count($ph->inputs['exams']) }} exame(s) · {{ count($ph->inputs['notes']) }} informação(ões)</span></span>
                        </a>
                    </li>
                @empty
                    <li class="muted small">Nenhuma fase ainda. Uma fase integra exames e informações escolhidos e, depois de revisada, atualiza a memória do caso.</li>
                @endforelse
            </ol>
        </aside>
    </div>
@endsection
