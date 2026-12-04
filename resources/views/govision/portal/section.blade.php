@extends('govision.layouts.app')
@section('title', \App\Http\Controllers\GoVision\PortalController::TABS[$tab])
@section('body_class', 'wide')
@php
    $portal = config('govision_portal');
    $p = fn (string $path) => str_starts_with($path, 'http') ? $path : $portal['origin'].$path;
    $items = ['revistas' => $portal['revistas'], 'videos' => $portal['videos'], 'livros' => $portal['livros']][$tab] ?? [];
@endphp
@section('content')
    @include('govision.portal._tabs')
    @if ($tab === 'canais')
        <div class="card dg-empty-section">
            <h2>Canais</h2>
            <p class="muted">Os canais parceiros ficam no DentalGO. Nesta demonstração, abra a página completa em uma nova aba.</p>
            <a class="btn btn-primary" href="{{ $p($portal['links']['canais']) }}" target="_blank" rel="noopener">Abrir Canais no DentalGO ↗</a>
        </div>
    @else
        <div class="dg-grid {{ $tab === 'videos' ? 'is-video' : '' }}">
            @foreach ($items as $it)
                <a class="dg-cover" href="{{ $p($it['link']) }}" target="_blank" rel="noopener" title="{{ $it['title'] }}">
                    <img src="{{ $p($it['image']) }}" alt="{{ $it['title'] ?: 'Capa' }}" loading="lazy">
                    @if ($tab === 'videos' && $it['title'])<span class="dg-cover-title">{{ $it['title'] }}</span>@endif
                </a>
            @endforeach
        </div>
    @endif
@endsection
