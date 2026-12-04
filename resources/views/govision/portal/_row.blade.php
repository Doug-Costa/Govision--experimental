{{-- Fileira de capas do portal: abre a página real do DentalGO em nova aba. --}}
<section class="dg-row">
    <div class="dg-row-head"><h2>{{ $title }}</h2>@isset($more)<a href="{{ $more }}">Veja mais</a>@endisset</div>
    <div class="dg-covers {{ $kind ?? '' }}">
        @foreach ($items as $it)
            <a class="dg-cover" href="{{ $p($it['link']) }}" target="_blank" rel="noopener" title="{{ $it['title'] }}">
                <img src="{{ $p($it['image']) }}" alt="{{ $it['title'] ?: 'Capa' }}" loading="lazy">
                @if (($kind ?? '') === 'is-video' && $it['title'])<span class="dg-cover-title">{{ $it['title'] }}</span>@endif
            </a>
        @endforeach
    </div>
</section>
