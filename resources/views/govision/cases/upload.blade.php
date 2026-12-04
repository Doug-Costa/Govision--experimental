@extends('govision.layouts.app')
@section('title', 'Enviar exame')
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Enviar exame'])
    <div class="page-head"><div>
        <h1>{{ $case->title }}</h1>
        <p class="muted">{{ $case->patient->name }} · Rascunho salvo</p>
    </div></div>
    @include('govision.partials.steps', ['current' => 'upload'])

    @if ($notice)
        <div class="notice" role="alert" tabindex="-1" data-autofocus>
            <p>{{ $notice['message'] }}</p>
            @if ($notice['action'] === 'retry_analysis')
                <form method="post" action="{{ route('gv.analyses.retry', $notice['analysis_id']) }}">@csrf
                    <button class="btn btn-primary" type="submit">Tentar análise novamente</button></form>
            @endif
        </div>
    @endif

    <section class="card" id="uploader"
             data-upload-url="{{ route('gv.exams.store', $case) }}"
             data-sample-url="{{ route('gv.exams.sample', $case) }}"
             data-max-bytes="{{ config('govision.upload.max_bytes') }}">
        <h2 class="card-title">Radiografia panorâmica</h2>
        <p class="muted">Use a panorâmica de exemplo ou uma imagem de teste sem identificação.</p>
        <div class="dropzone" data-dropzone>
            <strong>Arraste a imagem aqui</strong>
            <span class="muted small">JPG, PNG ou WebP · até {{ $maxMb }} MB</span>
            <div class="inline center">
                <label class="btn">Escolher arquivo<input type="file" accept="image/jpeg,image/png,image/webp" hidden data-file></label>
                @if ($hasSample)
                    <button class="btn btn-primary" type="button" data-sample>Usar panorâmica de exemplo</button>
                @endif
            </div>
            <div class="progress" hidden data-progress><div class="progress-bar" data-progress-bar></div></div>
        </div>
        <p class="error" role="alert" data-error hidden></p>
        <div class="form-foot">
            <a class="btn" href="{{ route('gv.patients.show', $case->patient_id) }}">Voltar ao cadastro</a>
            <a class="btn" href="{{ route('gv.cases.timeline', $case) }}">Anexar exames e fotos sem analisar</a>
            <span class="muted small">Adicione um exame para continuar</span>
        </div>
    </section>
@endsection
