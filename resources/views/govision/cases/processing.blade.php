@extends('govision.layouts.app')
@section('title', 'Processar exame')
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Processar exame'])
    <div class="page-head"><div>
        <h1>Preparando o caso</h1>
        <p class="muted">{{ $case->patient->name }} · {{ $case->title }}</p>
    </div></div>
    @include('govision.partials.steps', ['current' => 'process'])
    <section class="card" id="processing" data-status-url="{{ route('gv.analyses.show', $run) }}">
        <div class="card-head">
            <h2 class="card-title">Radiografia panorâmica</h2>
            <span class="pill pill-brand">Processamento demonstrativo</span>
        </div>
        <div class="scan">
            <img src="{{ route('gv.files.original', $exam) }}" alt="Panorâmica enviada">
            <div class="scan-line" aria-hidden="true"></div>
        </div>
        <div class="stage">
            <span class="stage-dot" aria-hidden="true"></span>
            <div><strong data-phrase aria-live="polite">Recebendo o exame…</strong>
                <div class="muted small" data-stage-label>Etapa 1 de 4</div></div>
            <span class="stage-pct" data-pct>0%</span>
        </div>
        <div class="progress"><div class="progress-bar" data-bar></div></div>
        <div class="chips">
            <span class="chip" data-chip="2">Leitura da imagem</span>
            <span class="chip" data-chip="3">Organização dos achados</span>
            <span class="chip" data-chip="3b">Contexto científico</span>
        </div>
        <div class="notice" role="alert" hidden data-notice></div>
        <div class="form-foot">
            <a class="btn" href="{{ route('gv.cases.upload', $case) }}">Cancelar e voltar ao envio</a>
            <span class="muted small">O exame permanece anexado ao rascunho.</span>
        </div>
    </section>
@endsection
