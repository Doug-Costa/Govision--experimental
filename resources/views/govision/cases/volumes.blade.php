@extends('govision.layouts.app')
@section('title', $case->title.' · volumes 3D')
@section('body_class', 'wide')
@php
    $manifestFile = public_path('viewer/.vite/manifest.json');
    $manifest = is_file($manifestFile) ? json_decode(file_get_contents($manifestFile), true) : [];
    $entry = $manifest['src/surface.js']['file'] ?? null;
    $busy = $volumes->contains(fn ($v) => $v->jobs->contains(fn ($j) => $j->busy()));
    $fmt = fn ($n) => number_format((float) $n, 1, ',', '.');
@endphp
@section('head')
    @if ($entry)<script type="module" src="{{ asset('viewer/'.$entry) }}"></script>@endif
@endsection
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Volumes 3D'])
    <div class="page-head">
        <div><h1>Volumes 3D</h1>
            <p class="muted">{{ $case->title }} · {{ $case->patient->name }} · <span class="case-uid">{{ $case->uid }}</span></p></div>
        <div class="actions">
            <a class="btn" href="{{ route('gv.cases.studio', $case) }}">Studio do caso</a>
            <a class="btn" href="{{ route('gv.cases.timeline', $case) }}">Exames e linha do tempo</a>
            <a class="btn" href="{{ route('gv.cases.phases', $case) }}">Fases e memória</a>
        </div>
    </div>
    @if (session('status'))<div class="notice notice-ok">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="notice notice-err">{{ $errors->first() }}</div>@endif
    <div class="notice">Experimento local. Superfícies vêm de segmentação por limiar no 3D Slicer: são aproximações geométricas para visualização, sem interpretação clínica. Coordenadas em mm (LPS) conforme o espaçamento declarado no arquivo.</div>

    @if ($busy)<div data-slicer-poll="{{ route('gv.cases.volumes.status', $case) }}" class="notice">O Slicer está processando. Esta página atualiza sozinha.</div>@endif

    <div class="vol-grid">
        <section class="vol-main">
            <div id="gv-surfaces" class="surf">
                <div class="surf-toolbar">
                    <button type="button" class="btn btn-sm" data-cam="front">Frente</button>
                    <button type="button" class="btn btn-sm" data-cam="top">Superior</button>
                    <button type="button" class="btn btn-sm" data-cam="side">Lateral</button>
                    <label class="small surf-op">Opacidade <input type="range" min="10" max="100" value="100" data-opacity></label>
                </div>
                <div class="surf-view" data-view3d></div>
                <p class="small muted" data-status3d>Abrindo…</p>
                @if ($surfaces->isNotEmpty())
                    <ul class="surf-list">
                        @foreach ($surfaces as $s)
                            @php $sf = $s->result['surface'] ?? []; @endphp
                            <li><label><input type="checkbox" data-surface data-url="{{ route('gv.files.slicer', [$s->id, 'surface.stl']) }}">
                                <strong>{{ $s->volume->title }}</strong> · limiar {{ $fmt($s->params['lower']) }}–{{ $fmt($s->params['upper']) }}
                                · {{ number_format($sf['triangles'] ?? 0, 0, ',', '.') }} triângulos
                                · {{ $fmt(($sf['volume_mm3'] ?? 0) / 1000) }} cm³</label>
                                <a class="small" href="{{ route('gv.files.slicer', [$s->id, 'surface.stl']) }}" download>STL</a></li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>

        <aside class="vol-side">
            @if ($enabled)
                <form method="post" action="{{ route('gv.cases.volumes.store', $case) }}" enctype="multipart/form-data" class="form card-lite">@csrf
                    <h3>Anexar volume</h3>
                    <input type="hidden" name="key" value="{{ \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(32)) }}">
                    <label class="field"><span>Arquivo (NRRD, NIfTI .nii.gz ou série DICOM em .zip · até {{ $maxMb }} MB)</span>
                        <input type="file" name="volume" accept=".nrrd,.nii.gz,.zip" required></label>
                    <label class="field"><span>Nome</span><input class="input input-sm" name="title" maxlength="120" value="{{ old('title', 'Tomografia') }}" required></label>
                    <label class="field"><span>Data de aquisição</span><input class="input input-sm" type="date" name="acquired_on" value="{{ old('acquired_on') }}"></label>
                    <button class="btn btn-primary">Enviar ao Slicer</button>
                </form>
            @else
                <div class="notice">O executor do Slicer não está habilitado neste ambiente.</div>
            @endif

            @forelse ($volumes as $v)
                @php $g = $v->geometry ?? []; @endphp
                <div class="card-lite vol-card">
                    <div class="vol-head"><strong>{{ $v->title }}</strong>
                        <span class="pill {{ $v->status === 'ready' ? 'pill-ok' : ($v->status === 'failed' ? 'pill-warn' : 'pill-gray') }}">{{ ['pending' => 'Lendo no Slicer', 'ready' => 'Pronto', 'failed' => 'Falhou'][$v->status] }}</span></div>
                    <div class="small muted">{{ \App\Models\GoVision\Volume::FORMAT_LABELS[$v->format] }} · {{ $v->acquiredLabel() }} · {{ $fmt($v->bytes / 1048576) }} MB</div>
                    @if ($v->status === 'ready')
                        <img class="vol-preview" src="{{ route('gv.files.volume.preview', $v->id) }}" alt="Projeção axial do volume {{ $v->title }}">
                        <dl class="viewer-tech">
                            <dt>Matriz</dt><dd>{{ implode(' × ', $g['dimensions'] ?? []) }}</dd>
                            <dt>Espaçamento</dt><dd>{{ implode(' × ', $g['spacing_mm'] ?? []) }} mm</dd>
                            <dt>Intensidade</dt><dd>{{ $fmt($g['range'][0] ?? 0) }} a {{ $fmt($g['range'][1] ?? 0) }} (p50 {{ $fmt($g['percentiles']['50'] ?? 0) }}, p99 {{ $fmt($g['percentiles']['99'] ?? 0) }})</dd>
                        </dl>
                        <form method="post" action="{{ route('gv.volumes.surface', $v->id) }}" class="form">@csrf
                            <div class="inline">
                                <label class="field"><span>Limiar inferior</span><input class="input input-sm" name="lower" type="number" step="any" value="{{ old('lower', 1200) }}"></label>
                                <label class="field"><span>Superior</span><input class="input input-sm" name="upper" type="number" step="any" value="{{ old('upper', (int) ($g['range'][1] ?? 4000)) }}"></label>
                            </div>
                            <div class="inline">
                                <label class="field"><span>Suavização (0–1)</span><input class="input input-sm" name="smoothing" type="number" step="0.1" min="0" max="1" value="0.5"></label>
                                <label class="field"><span>Redução de malha (0–0,95)</span><input class="input input-sm" name="decimate" type="number" step="0.05" min="0" max="0.95" value="0.5"></label>
                            </div>
                            <label class="small"><input type="checkbox" name="largest_only" value="1"> Manter só a maior peça</label>
                            <button class="btn btn-sm">Gerar superfície no Slicer</button>
                        </form>
                    @elseif ($v->status === 'failed')
                        <p class="small">{{ $v->error }}</p>
                    @endif
                    @if ($v->jobs->isNotEmpty())
                        <details class="small"><summary>Tarefas no Slicer ({{ $v->jobs->count() }})</summary>
                            <ul class="vol-jobs">@foreach ($v->jobs as $j)
                                <li>#{{ $j->id }} {{ $j->label() }} · {{ \App\Models\GoVision\SlicerJob::STATUS_LABELS[$j->status] }}
                                    @if ($j->error) · {{ $j->error }} @endif
                                    @if ($j->finished_at) · {{ $j->finished_at->format('d/m H:i') }} @endif
                                    @if ($j->result['slicer'] ?? null) · Slicer {{ $j->result['slicer'] }} @endif</li>
                            @endforeach</ul></details>
                    @endif
                </div>
            @empty
                <p class="muted small">Nenhum volume anexado.</p>
            @endforelse
        </aside>
    </div>
@endsection
