@extends('govision.layouts.app')
@section('title', 'Exame #'.$exam->id.' · visualizador')
@section('body_class', 'wide')
@php
    $manifestFile = public_path('viewer/.vite/manifest.json');
    $manifest = is_file($manifestFile) ? json_decode(file_get_contents($manifestFile), true) : [];
    $entry = $manifest['src/main.js']['file'] ?? null;
    $dicom = $exam->dicom ?? [];
    $sp = $exam->spacing();
@endphp
@section('head')
    @if ($exam->isDicom() && $entry)
        <script type="module" src="{{ asset('viewer/'.$entry) }}"></script>
    @endif
@endsection
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Visualizador do exame #'.$exam->id])
    <div class="page-head">
        <div><h1>{{ $exam->modalityLabel() }} · {{ $exam->acquiredLabel() }}</h1>
            <p class="muted">{{ $case->title }} · {{ $case->patient->name }} · exame #{{ $exam->id }}@if ($exam->isDicom()) · DICOM {{ $dicom['modality'] ?? '' }}@endif</p></div>
        <div class="actions">
            <a class="btn" href="{{ route('gv.cases.timeline', $case) }}">Voltar à linha do tempo</a>
            <a class="btn" href="{{ route('gv.cases.phases', $case) }}">Fases e memória</a>
        </div>
    </div>

    @if (! $exam->isDicom())
        <div class="notice">O visualizador com marcações desta etapa abre exames DICOM. Esta imagem continua disponível na linha do tempo.</div>
        <p><img class="viewer-fallback" src="{{ route('gv.files.original', $exam->id) }}" alt="Exame #{{ $exam->id }}"></p>
    @elseif (! $entry)
        <div class="notice">O pacote do visualizador não foi compilado neste ambiente (public/viewer).</div>
    @else
        <div id="gv-viewer" class="viewer" data-dicom-url="{{ route('gv.files.dicom', $exam->id) }}" data-marks-url="{{ route('gv.exams.marks', $exam->id) }}">
            <div class="viewer-main">
                <div class="viewer-toolbar" role="toolbar" aria-label="Ferramentas">
                    <button type="button" class="btn btn-sm" data-tool="wl" title="Botão esquerdo: janela/nível">Contraste</button>
                    <button type="button" class="btn btn-sm" data-tool="length">Medida</button>
                    <button type="button" class="btn btn-sm" data-tool="angle">Ângulo</button>
                    <button type="button" class="btn btn-sm" data-tool="arrow">Seta</button>
                    <button type="button" class="btn btn-sm" data-tool="ellipse">Região</button>
                    <button type="button" class="btn btn-sm" data-tool="point">Ponto</button>
                    <span class="viewer-sep"></span>
                    <button type="button" class="btn btn-sm" data-invert>Inverter</button>
                    <button type="button" class="btn btn-sm" data-reset>Restaurar</button>
                    <span class="viewer-hint muted">Botão do meio: mover · botão direito: zoom</span>
                </div>
                <div class="viewer-canvas" data-viewport></div>
            </div>
            <aside class="viewer-side">
                <div class="viewer-calib {{ $sp ? 'is-declared' : 'is-none' }}">
                    @if ($sp)
                        <strong>Calibração declarada, não verificada</strong>
                        <span>{{ $sp[1] }} × {{ $sp[0] }} mm/pixel ({{ ($dicom['calibration'] ?? '') === 'imager_pixel_spacing' ? 'no detector' : 'no objeto' }}). Medidas em mm (*) dependem da ampliação da técnica; confirme com referência conhecida antes de uso clínico.</span>
                    @else
                        <strong>Sem calibração</strong>
                        <span>O arquivo não informa espaçamento de pixel: medidas ficam em pixels.</span>
                    @endif
                </div>
                <div class="viewer-versions">
                    <span data-version class="muted">—</span>
                    @if ($versions->count() > 1)
                        <select class="input input-sm" data-versions aria-label="Versões salvas">
                            <option value="">Versão atual</option>
                            @foreach ($versions as $ver)<option value="{{ $ver->version }}">Versão {{ $ver->version }} · {{ $ver->count }} marca(s) · {{ $ver->created_at?->format('d/m/Y H:i') }}</option>@endforeach
                        </select>
                    @endif
                </div>
                <h3>Marcações</h3>
                <ol class="viewer-marks" data-marks></ol>
                <button type="button" class="btn btn-primary" data-save disabled>Salvar nova versão</button>
                <p class="viewer-status" data-status role="status">Abrindo…</p>
                <dl class="viewer-tech">
                    <dt>Dimensões</dt><dd>{{ $dicom['columns'] ?? $exam->width }} × {{ $dicom['rows'] ?? $exam->height }} px</dd>
                    @if (! empty($dicom['bits_stored']))<dt>Profundidade</dt><dd>{{ $dicom['bits_stored'] }} bits</dd>@endif
                    @if (! empty($dicom['manufacturer']))<dt>Equipamento</dt><dd>{{ $dicom['manufacturer'] }}</dd>@endif
                    @if (! empty($dicom['identifiers_present']))<dt>Cabeçalho</dt><dd>contém identificação do paciente (não copiada para o GO Vision)</dd>@endif
                </dl>
            </aside>
        </div>
    @endif
@endsection
