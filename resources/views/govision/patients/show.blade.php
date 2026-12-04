@extends('govision.layouts.app')
@section('title', $patient->name)
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Pacientes e casos'])
    <div class="page-head">
        <div><h1>{{ $patient->name }}</h1><p class="muted">Ficha do paciente</p></div>
        <a class="btn btn-primary" href="{{ route('gv.cases.create', ['patient' => $patient->id]) }}">+ Novo caso para este paciente</a>
    </div>
    <section class="card">
        <h2 class="card-title">Dados do paciente</h2>
        <dl class="grid-2 data">
            <div><dt>Telefone</dt><dd>{{ $patient->phone ?: '—' }}</dd></div>
            <div><dt>Contato adicional</dt><dd>{{ $patient->extra_contact ?: '—' }}</dd></div>
            <div><dt>E-mail</dt><dd>{{ $patient->email ?: '—' }}</dd></div>
            <div><dt>CPF</dt><dd>{{ $patient->cpf_last4 ? '•••.•••.•'.substr($patient->cpf_last4, 0, 2).'-'.substr($patient->cpf_last4, 2) : '—' }}</dd></div>
        </dl>
    </section>
    <section class="card">
        <h2 class="card-title">Casos, panorâmicas e avaliações</h2>
        @forelse ($patient->cases as $c)
            @php($exam = $c->exams->first())
            @php($run = $exam?->runs->first())
            <div class="row">
                <div>
                    <strong>{{ $c->title }}</strong>
                    <div class="muted small">{{ $c->created_at->format('d/m/Y') }}
                        @if ($exam) · {{ $c->exams->count() }} {{ $c->exams->count() === 1 ? 'exame' : 'exames' }}@endif
                        @if ($run && $run->review_version) · revisão v{{ $run->review_version }}@endif
                    </div>
                </div>
                <div class="row-actions">
                    @include('govision.partials.status', ['status' => $c->status])
                    <a class="btn btn-primary" href="{{ route('gv.cases.studio', $c) }}">Abrir no Studio →</a>
                    @if ($exam)<a class="btn" href="{{ route('gv.files.original', $exam) }}" target="_blank" rel="noopener">Panorâmica</a>@endif
                    @if ($run && $run->status === 'ready_for_review')<a class="btn" href="{{ route('gv.cases.report', $c) }}" target="_blank" rel="noopener">Avaliação</a>@endif
                </div>
            </div>
        @empty
            <p class="empty">Nenhum caso encontrado.</p>
        @endforelse
    </section>
@endsection
