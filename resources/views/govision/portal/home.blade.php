@extends('govision.layouts.app')
@section('title', 'DentalGo | Conhecimento científico em Odontologia')
@section('body_class', 'wide')
@php
    $portal = config('govision_portal');
    $p = fn (string $path) => str_starts_with($path, 'http') ? $path : $portal['origin'].$path;
@endphp
@section('content')
    @include('govision.portal._tabs')
    <h1 class="dg-title">DentalGo <span class="dg-title-sep">|</span> Conhecimento científico em Odontologia</h1>

    @if ($portal['banners'])
        <div class="dg-carousel" data-carousel>
            @foreach ($portal['banners'] as $i => $b)
                <a class="dg-slide" href="{{ $p($b['link']) }}" target="_blank" rel="noopener" @if ($i) hidden @endif data-slide>
                    <img src="{{ $p($b['image']) }}" alt="Edição em destaque" @if ($i) loading="lazy" @endif></a>
            @endforeach
            <button class="dg-car-nav prev" type="button" data-carousel-prev aria-label="Anterior">‹</button>
            <button class="dg-car-nav next" type="button" data-carousel-next aria-label="Próximo">›</button>
            <div class="dg-dots">@foreach ($portal['banners'] as $i => $b)<button type="button" data-dot="{{ $i }}" aria-label="Banner {{ $i + 1 }}" class="{{ $i ? '' : 'is-active' }}"></button>@endforeach</div>
        </div>
    @endif

    {{-- GO Vision integrado ao DentalGO: mesma conta, mesmo fluxo. --}}
    <section class="dg-vision-hero">
        <div class="dg-vision-copy">
            <span class="dg-badge">Novo no DentalGO</span>
            <h2>GO Vision</h2>
            <p>Envie uma radiografia panorâmica e receba, em segundos, os achados marcados na imagem, o relatório radiográfico e um plano de tratamento com as fontes do acervo DentalGO. Você revisa, ajusta e aprova cada ponto.</p>
            <div class="inline">
                <a class="btn btn-primary" href="{{ route('gv.patients.create') }}">Analisar uma panorâmica</a>
                <a class="btn" href="{{ route('gv.patients.index') }}">Pacientes e casos</a>
            </div>
        </div>
        <dl class="dg-vision-stats">
            <div><dt>Pacientes</dt><dd>{{ $stats['patients'] }}</dd></div>
            <div><dt>Casos</dt><dd>{{ $stats['cases'] }}</dd></div>
            <div><dt>Análises prontas</dt><dd>{{ $stats['analyses'] }}</dd></div>
        </dl>
        @if ($recent->isNotEmpty())
            <div class="dg-vision-recent">
                <span class="muted small">Continuar de onde parou</span>
                @foreach ($recent as $c)
                    <a href="{{ route('gv.cases.studio', $c) }}"><strong>{{ $c->title }}</strong><span class="muted small">{{ $c->patient->name }} · {{ ['draft' => 'Rascunho', 'processing' => 'Processando', 'in_review' => 'Em revisão', 'reviewed' => 'Revisado'][$c->status] ?? $c->status }}</span></a>
                @endforeach
            </div>
        @endif
    </section>

    @include('govision.portal._row', ['title' => 'Novidades', 'items' => $portal['novidades'], 'more' => route('gv.portal.section', 'revistas')])
    @include('govision.portal._row', ['title' => 'Vídeos Recentes', 'items' => $portal['videos'], 'kind' => 'is-video', 'more' => route('gv.portal.section', 'videos')])
    @include('govision.portal._row', ['title' => 'GoBooks', 'items' => $portal['livros'], 'more' => route('gv.portal.section', 'livros')])
@endsection
