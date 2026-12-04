@extends('govision.layouts.app')
@section('title', $case->title.' · nova fase')
@section('body_class', 'wide')
@php
    $cats = \App\Models\GoVision\CaseNoteRevision::CATEGORIES;
    $old = old('exams');
    // Padrão: exames que ainda não entraram em fase selada; notas: todas.
    $checkedExam = fn ($e) => is_array($old) ? in_array((string) $e->id, $old, true) : ! in_array($e->id, $usedBefore, true);
    $oldNotes = old('notes');
@endphp
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Nova fase'])
    <div class="page-head">
        <div><h1>Fase {{ $number }}</h1>
            <p class="muted">{{ $case->title }} · {{ $case->patient->name }}
                @if ($last) · parte da memória selada na fase {{ $last->number }} @else · primeira fase do caso @endif</p></div>
        <div class="actions"><a class="btn" href="{{ route('gv.cases.phases', $case) }}">Voltar às fases</a></div>
    </div>
    @if ($errors->any())<div class="notice warn" role="alert">@foreach ($errors->all() as $err)<p>{{ $err }}</p>@endforeach</div>@endif

    <form method="post" action="{{ route('gv.cases.phases.store', $case) }}" class="card form">@csrf
        <input type="hidden" name="idempotency_key" value="{{ $key }}">
        <label class="field"><span>Título da fase</span>
            <input class="input" name="title" maxlength="120" required value="{{ old('title', $last ? 'Reavaliação' : 'Avaliação inicial') }}"></label>
        <label class="field"><span>Pergunta ou objetivo desta fase <span class="muted small">(opcional, sem nome do paciente)</span></span>
            <textarea class="input" name="question" rows="2" maxlength="600" placeholder="Ex.: reavaliar a lesão do 36 após o tratamento endodôntico">{{ old('question') }}</textarea></label>

        <h2 class="section-title">Exames e fotos <span class="muted small">(até {{ \App\GoVision\Phase\PhaseInputs::MAX_EXAMS }})</span></h2>
        @forelse ($exams as $e)
            @php($run = $e->runs->firstWhere('status', 'ready_for_review'))
            <label class="pick-row">
                <input type="checkbox" name="exams[]" value="{{ $e->id }}" @checked($checkedExam($e))>
                <img class="pick-thumb" src="{{ route('gv.files.original', $e) }}" alt="" loading="lazy">
                <span><strong>{{ $e->modalityLabel() }} #{{ $e->id }}</strong>
                    <span class="muted small d-block">{{ $e->acquiredLabel() }}{{ $e->regionLabel() ? ' · '.$e->regionLabel() : '' }}</span>
                    <span class="small d-block">
                        @if ($run)<span class="pill pill-brand">Achados revisados entram como base</span>
                        @else<span class="pill pill-gray">A IA lê a imagem nesta fase</span>@endif
                        @if (in_array($e->id, $usedBefore, true))<span class="pill pill-gray">Já usado na fase {{ $last->number }}</span>@endif
                    </span></span>
            </label>
        @empty
            <p class="empty">Nenhum arquivo no caso. <a href="{{ route('gv.cases.timeline', $case) }}">Adicione exames e fotos</a>.</p>
        @endforelse

        <h2 class="section-title">Informações clínicas</h2>
        @forelse ($notes as $n)
            <label class="pick-row">
                <input type="checkbox" name="notes[]" value="{{ $n->note_key }}" @checked(is_array($oldNotes) ? in_array($n->note_key, $oldNotes, true) : true)>
                <span><strong>{{ $n->categoryLabel() }}</strong> <span class="muted small">{{ $n->notedLabel() }} · revisão {{ $n->revision }}</span>
                    <span class="small d-block note-body">{{ \Illuminate\Support\Str::limit($n->body, 220) }}</span></span>
            </label>
        @empty
            <p class="muted small">Sem informações clínicas. Elas podem ser registradas na <a href="{{ route('gv.cases.timeline', $case) }}#informacoes">linha do tempo</a>.</p>
        @endforelse

        <div class="notice small">
            <p>Ao consolidar, o GO Vision envia ao modelo as imagens escolhidas (cópias sem metadados), os achados já revisados, as informações clínicas e a memória selada, sem o nome do paciente. Depois busca fontes no acervo para os problemas. Nada é gravado na memória até você revisar e selar a fase.</p>
        </div>
        <div class="form-foot"><button class="btn btn-primary" type="submit">Consolidar fase {{ $number }}</button></div>
    </form>
@endsection
