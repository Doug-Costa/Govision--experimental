@extends('govision.layouts.app')
@section('title', 'Cefalometria · exame #'.$exam->id)
@section('body_class', 'wide studio-body')
@php
    $manifestFile = public_path('viewer/.vite/manifest.json');
    $manifest = is_file($manifestFile) ? json_decode(file_get_contents($manifestFile), true) : [];
    $entry = $manifest['src/ceph.js']['file'] ?? null;
@endphp
@section('head')
    @if ($entry)<script type="module" src="{{ asset('viewer/'.$entry) }}"></script>@endif
@endsection
@section('content')
<div class="studio ceph" id="gv-ceph" data-url="{{ route('gv.exams.ceph', $exam->id) }}">
    <header class="st-head">
        <div class="st-id">
            <a class="st-back" href="{{ route('gv.cases.studio', [$case, 'item' => 'exam:'.$exam->id]) }}" title="Voltar ao Studio">‹</a>
            <div>
                <div class="st-eyebrow">Cefalometria lateral · Steiner e Tweed essenciais</div>
                <h1>{{ $case->patient->name }} <span class="st-case">· Telerradiografia · {{ $exam->acquiredLabel() }}</span></h1>
            </div>
        </div>
        <div class="st-phase"><span class="st-chip" data-version>Sem traçado salvo</span>
            @if ($versions->count())
                <select class="input input-sm" data-versions aria-label="Versões do traçado">
                    <option value="">Versão atual</option>
                    @foreach ($versions as $v)<option value="{{ $v->version }}">Versão {{ $v->version }} · {{ $v->created_at->format('d/m/Y H:i') }}</option>@endforeach
                </select>
            @endif
        </div>
        <div class="st-actions">
            <button type="button" class="btn st-btn-ghost" data-undo>Desfazer ponto</button>
            <button type="button" class="btn btn-primary" data-save disabled>Salvar traçado</button>
        </div>
    </header>

    <div class="ceph-grid">
        <nav class="st-rail ceph-steps" aria-label="Pontos cefalométricos">
            <div class="ceph-progress"><b data-count>0</b> de {{ count($landmarks) }} pontos</div>
            <ol data-steps>
                @foreach ($landmarks as $k => [$abbr, $name, $hint])
                    <li><button type="button" data-step="{{ $k }}"><span class="ceph-abbr">{{ $abbr }}</span>
                        <span class="ceph-name">{{ $name }}</span><span class="ceph-hint">{{ $hint }}</span></button></li>
                @endforeach
            </ol>
        </nav>

        <main class="st-stage">
            <div class="st-tools">
                <div class="st-tools-title" data-prompt>Clique na imagem para marcar <strong>S — Sela</strong>.</div>
                <div class="st-tools-btns">
                    <button type="button" class="st-tool" data-zoom="in">+</button>
                    <button type="button" class="st-tool" data-zoom="out">−</button>
                    <button type="button" class="st-tool" data-zoom="fit">Ajustar</button>
                    <button type="button" class="st-tool" data-invert>Inverter</button>
                    <button type="button" class="st-tool" data-lines>Linhas</button>
                </div>
            </div>
            <div class="st-canvas ceph-canvas" data-canvas>
                <div class="ceph-layer" data-layer>
                    <img data-img alt="Telerradiografia" draggable="false">
                    <svg data-svg xmlns="http://www.w3.org/2000/svg"></svg>
                </div>
                <span class="st-canvas-tag">Arraste um ponto para ajustar · roda: zoom · espaço + arrastar: mover</span>
            </div>
            <p class="st-caption" data-status role="status">Abrindo…</p>
        </main>

        <aside class="st-panel">
            <div class="st-tabs"><button type="button" class="is-on">Medidas</button></div>
            <div class="st-pane">
                <table class="ceph-table">
                    <thead><tr><th>Medida</th><th>Valor</th><th>Ref.</th></tr></thead>
                    <tbody data-measures>
                        @foreach ($measures as $k => [$name, $mean, $sd, $unit])
                            <tr data-measure="{{ $k }}"><td>{{ $name }}</td><td data-val>—</td><td class="muted">{{ $mean }} ± {{ $sd }}{{ $unit }}</td></tr>
                            <tr class="ceph-read" data-read="{{ $k }}" hidden><td colspan="3"></td></tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="small muted">Pontos marcados pelo profissional; ângulos calculados no servidor ao salvar. Referências gerais para adultos: variam com idade e população e não substituem o diagnóstico.</p>
                @if ($exam->spacing())<p class="small muted">Espaçamento declarado no DICOM aplicado aos ângulos (não verificado).</p>@endif
            </div>
        </aside>
    </div>
    <template data-landmarks>@json(collect($landmarks)->map(fn ($l) => ['abbr' => $l[0], 'name' => $l[1]]))</template>
</div>
@endsection
