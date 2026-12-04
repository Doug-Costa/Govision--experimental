@php
    $v = fn ($f) => route('gv.asset', $f).'?v='.substr(md5_file(resource_path('govision/'.$f)), 0, 10);
    // Casca do DentalGO (cópia de interface): imagens e ícones vêm do próprio portal.
    $portal = config('govision_portal');
    $p = fn (string $path) => str_starts_with($path, 'http') ? $path : $portal['origin'].$path;
    $route = (string) request()->route()?->getName();
    $inVision = str_starts_with($route, 'gv.patients.') || str_starts_with($route, 'gv.cases.') || str_starts_with($route, 'gv.analyses.');
    $tab = $tab ?? null;
    $nav = [
        ['home', 'Home', route('gv.home'), $route === 'gv.home' || ($tab === 'principal'), false],
        ['go-intelligence', 'GoIntelligence', $p($portal['links']['gointelligence']), false, true],
        ['gotalks', 'GoTalks', $p($portal['links']['gotalks']), false, true],
        ['revistas', 'Revistas', route('gv.portal.section', 'revistas'), $tab === 'revistas', false],
        ['videos', 'Vídeos', route('gv.portal.section', 'videos'), $tab === 'videos', false],
        ['livros', 'Livros', route('gv.portal.section', 'livros'), $tab === 'livros', false],
        ['canais', 'Canais', route('gv.portal.section', 'canais'), $tab === 'canais', false],
        ['study-club', 'Study Club', $p($portal['links']['studyclub']), false, true],
        ['scholar', 'Scholar', $p($portal['links']['scholar']), false, true],
    ];
@endphp
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'GO Vision') · DentalGO</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ $v('app.css') }}">
    <script src="{{ $v('app.js') }}" defer></script>
    @yield('head')
</head>
<body class="dg @yield('body_class')">
<header class="dg-top">
    <button class="dg-burger" type="button" data-sidebar-toggle aria-label="Abrir menu" aria-controls="dg-side" aria-expanded="false">
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M3 6h18M3 12h18M3 18h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
    </button>
    <a class="dg-logo" href="{{ route('gv.home') }}"><img src="{{ $p($portal['logo']) }}" alt="DentalGO" width="140" height="28"></a>
    <form class="dg-search" action="{{ route('gv.patients.index') }}" method="get" role="search">
        <input type="search" name="q" placeholder="Pesquisar pacientes e casos…" value="{{ request('q') }}" aria-label="Pesquisar">
        <button type="submit" aria-label="Pesquisar"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/><path d="m20 20-4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
    </form>
    <div class="dg-right">
        <span class="dg-lang"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M3 12h18M12 3c3 3.5 3 14.5 0 18M12 3c-3 3.5-3 14.5 0 18" fill="none" stroke="currentColor" stroke-width="1.8"/></svg> PT-BR</span>
        @isset($viewer)
            <details class="dg-user">
                <summary><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><circle cx="12" cy="12" r="10" fill="none" stroke="currentColor" stroke-width="1.8"/><circle cx="12" cy="10" r="3.2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M6.5 18.5c1.3-2.3 3.2-3.4 5.5-3.4s4.2 1.1 5.5 3.4" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>
                    <span>{{ $viewer->name }}</span></summary>
                <div class="dg-user-menu">
                    <a href="{{ route('gv.patients.index') }}">GO Vision · pacientes e casos</a>
                    <a href="{{ $p($portal['links']['minhaconta']) }}" target="_blank" rel="noopener">Minha conta ↗</a>
                    <form method="post" action="{{ route('gv.logout') }}">@csrf<button type="submit" class="dg-danger">Sair</button></form>
                </div>
            </details>
        @endisset
    </div>
</header>
<div class="dg-shell">
    <div class="dg-backdrop" data-sidebar-backdrop hidden></div>
    <aside class="dg-side" id="dg-side" data-sidebar aria-label="Menu lateral">
        <nav class="dg-nav">
            @foreach ($nav as [$icon, $label, $href, $active, $external])
                @if ($loop->index === 2)
                    {{-- GO Vision: ferramenta nova, integrada ao menu do DentalGO. --}}
                    <a class="dg-item dg-vision {{ $inVision ? 'is-active' : '' }}" href="{{ route('gv.patients.index') }}" @if ($inVision) aria-current="page" @endif>
                        <svg class="dg-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-6.5 10-6.5S22 12 22 12s-3.6 6.5-10 6.5S2 12 2 12Z" fill="none" stroke="currentColor" stroke-width="1.8"/><circle cx="12" cy="12" r="3.2" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>
                        GO Vision <span class="dg-badge">Novo</span></a>
                    @if ($inVision)
                        <a class="dg-sub {{ str_starts_with($route, 'gv.patients.index') ? 'is-active' : '' }}" href="{{ route('gv.patients.index') }}">Pacientes e casos</a>
                        <a class="dg-sub {{ $route === 'gv.patients.create' ? 'is-active' : '' }}" href="{{ route('gv.patients.create') }}">Novo paciente</a>
                    @endif
                @endif
                <a class="dg-item {{ $active ? 'is-active' : '' }} {{ $icon === 'go-intelligence' ? 'dg-gi' : '' }}" href="{{ $href }}" @if ($external) target="_blank" rel="noopener" @endif @if ($active) aria-current="page" @endif>
                    <img class="dg-ico" src="{{ $p($portal['icons'].$icon.'.svg') }}" alt="" width="20" height="20"> {{ $label }}@if ($external)<span class="dg-ext" aria-label="abre o DentalGO">↗</span>@endif</a>
            @endforeach
            <a class="dg-item" href="{{ $portal['links']['faleconosco'] }}" target="_blank" rel="noopener">
                <svg class="dg-ico" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M12 11v5M12 8h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg> Fale conosco</a>
        </nav>
        @isset($viewer)
            <div class="dg-access">
                <div class="dg-access-title">ACESSO</div>
                <div class="dg-access-user"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><circle cx="12" cy="12" r="10" fill="none" stroke="currentColor" stroke-width="1.8"/><circle cx="12" cy="10" r="3.2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M6.5 18.5c1.3-2.3 3.2-3.4 5.5-3.4s4.2 1.1 5.5 3.4" fill="none" stroke="currentColor" stroke-width="1.8"/></svg> {{ $viewer->name }}</div>
                <a class="dg-access-link" href="{{ $p($portal['links']['minhaconta']) }}" target="_blank" rel="noopener">Minha Conta</a>
                <form method="post" action="{{ route('gv.logout') }}">@csrf<button class="dg-access-link dg-danger" type="submit">Sair</button></form>
            </div>
        @endisset
    </aside>
    <main class="content" id="conteudo">
        @if (session('status') && ! request()->routeIs('gv.cases.show'))
            <div class="flash" role="status">{{ session('status') }}</div>
        @endif
        @yield('content')
    </main>
</div>
@yield('modals')
</body>
</html>
