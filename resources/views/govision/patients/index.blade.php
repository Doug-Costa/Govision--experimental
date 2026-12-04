@extends('govision.layouts.app')
@section('title', 'Pacientes e casos')
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Pacientes e casos'])
    <div class="page-head">
        <div>
            <h1>Pacientes e casos</h1>
            <p class="muted">Abra a ficha do paciente ou retome um caso recente.</p>
        </div>
        <div class="actions">
            <a class="btn" href="{{ route('gv.patients.create') }}">+ Cadastrar paciente</a>
            <a class="btn btn-primary" href="{{ route('gv.cases.create') }}">+ Novo caso</a>
        </div>
    </div>

    <section class="card">
        <form method="get" action="{{ route('gv.patients.index') }}" class="field">
            <span>Buscar paciente ou caso</span>
            <input class="input" type="search" name="q" value="{{ $q }}" placeholder="Ex.: Paciente Demo 01" autocomplete="off">
        </form>
        <h2 class="section-title">Pacientes</h2>
        @forelse ($patients as $p)
            <div class="row">
                <div><strong>{{ $p->name }}</strong><div class="muted small">{{ $p->cases_count }} {{ $p->cases_count === 1 ? 'caso' : 'casos' }}</div></div>
                <a class="btn" href="{{ route('gv.patients.show', $p) }}">Abrir ficha →</a>
            </div>
        @empty
            <p class="empty">Nenhum paciente encontrado.</p>
        @endforelse
    </section>

    <section class="card">
        <h2 class="section-title">Casos recentes</h2>
        @forelse ($cases as $c)
            <div class="row">
                <div><strong>{{ $c->title }}</strong><div class="muted small">{{ $c->patient->name }} · {{ $c->created_at->format('d/m/Y') }}</div></div>
                <div class="row-actions">
                    @include('govision.partials.status', ['status' => $c->status])
                    <a class="btn btn-primary" href="{{ route('gv.cases.studio', $c) }}">Abrir no Studio →</a>
                </div>
            </div>
        @empty
            <p class="empty">Nenhum caso encontrado.</p>
        @endforelse
    </section>
@endsection
