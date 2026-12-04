@extends('govision.layouts.app')
@section('title', $case->title.' · comparar exames')
@section('body_class', 'wide')
@php
    $lats = \App\Models\GoVision\Exam::LATERALITY;
    $roles = $mode === 'contexto' ? ['Imagem de contexto', 'Imagem em revisão'] : ['Anterior', 'Atual'];
    $swap = route('gv.cases.compare', [$case, 'a' => $b->id, 'b' => $a->id] + ($mode === 'contexto' ? ['modo' => 'contexto'] : []));
@endphp
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Comparar exames'])
    <div class="page-head">
        <div><h1>{{ $mode === 'contexto' ? 'Leitura complementar' : 'Comparar exames' }}</h1>
            <p class="muted">{{ $case->title }} · {{ $case->patient->name }}</p></div>
        <div class="actions">
            <a class="btn" href="{{ route('gv.cases.timeline', $case) }}">Voltar aos arquivos do caso</a>
            <a class="btn" href="{{ $swap }}">Trocar {{ $mode === 'contexto' ? 'os lados' : 'anterior e atual' }}</a>
        </div>
    </div>

    <div class="notice" role="note">
        <p><strong>Somente visualização.</strong>
            @if ($mode === 'contexto')
                As imagens se complementam para a mesma pergunta. Quando uma observação vier de uma só imagem, indique a origem; discordâncias ficam explícitas para a revisão profissional.
            @else
                Diferenças de projeção, posição, ampliação ou qualidade podem simular mudanças. Não há sobreposição, alinhamento automático nem medição, e esta tela não indica progressão ou regressão.
            @endif
        </p>
        @foreach ($warnings as $w)<p class="small">⚠ {{ $w }}</p>@endforeach
    </div>

    <div class="compare" data-compare>
        <div class="inline compare-bar">
            <label class="check"><input type="checkbox" data-cmp-link @disabled(! $linkable)> Vincular zoom e posição</label>
            @unless ($linkable)<span class="muted small">disponível só para imagens da mesma modalidade</span>@endunless
        </div>
        <div class="compare-grid">
            @foreach ([$a, $b] as $i => $e)
                @php($run = $annotated[$e->id])
                <section class="card compare-panel" data-cmp-panel aria-label="{{ $roles[$i] }}: {{ $e->modalityLabel() }} #{{ $e->id }}">
                    <div class="card-head">
                        <div>
                            <span class="pill {{ $i === 0 ? 'pill-gray' : 'pill-brand' }}">{{ $roles[$i] }}</span>
                            <strong>{{ $e->modalityLabel() }} #{{ $e->id }}</strong>
                            <div class="muted small">Aquisição: {{ $e->acquiredLabel() }}
                                · {{ $e->regionLabel() ?? 'região não informada' }}
                                · {{ $e->laterality ? ($lats[$e->laterality] ?? '') : 'lado não informado' }}
                                @if ($e->viewLabel()) · vista {{ mb_strtolower($e->viewLabel()) }}@endif</div>
                        </div>
                        <div class="inline">
                            @if ($run)<label class="check small"><input type="checkbox" data-cmp-marks> Marcações aprovadas</label>@endif
                            <button class="btn btn-sm" type="button" data-cmp-zoom="-1" aria-label="Diminuir zoom">−</button>
                            <span class="small" data-cmp-zoom-label>100%</span>
                            <button class="btn btn-sm" type="button" data-cmp-zoom="1" aria-label="Aumentar zoom">+</button>
                            <button class="btn btn-sm" type="button" data-cmp-fit>Ajustar</button>
                            <a class="btn btn-sm" href="{{ route('gv.files.original', $e) }}" target="_blank" rel="noopener">Original</a>
                        </div>
                    </div>
                    <div class="cmp-stage" data-cmp-stage tabindex="0" aria-label="Arraste para mover; use a roda do mouse para zoom">
                        <img src="{{ route('gv.files.original', $e) }}" alt="{{ $roles[$i] }}: {{ $e->modalityLabel() }} #{{ $e->id }}" draggable="false"
                             data-original="{{ route('gv.files.original', $e) }}" @if ($run) data-annotated="{{ route('gv.files.annotated', $run) }}" @endif>
                    </div>
                    @if ($e->description)<p class="small">{{ $e->description }}</p>@endif
                </section>
            @endforeach
        </div>
    </div>
@endsection
