<nav class="dg-tabs" aria-label="Seções">
    @foreach (\App\Http\Controllers\GoVision\PortalController::TABS as $key => $label)
        <a class="dg-tab {{ $tab === $key ? 'is-active' : '' }}" href="{{ $key === 'principal' ? route('gv.home') : route('gv.portal.section', $key) }}" @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
