@extends('govision.layouts.app')
@section('title', 'Novo caso')
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Novo caso'])
    <div class="page-head"><div>
        <h1>Paciente e caso</h1>
        <p class="muted">Selecione um paciente já cadastrado ou crie a ficha antes de enviar o exame.</p>
    </div></div>
    @include('govision.partials.steps', ['current' => 'case'])
    <form class="card form" method="post" action="{{ route('gv.cases.store') }}">
        @csrf
        <div class="field"><span>Paciente</span>
            <div class="inline">
                <select class="input" name="patient_id" required>
                    <option value="">Selecione…</option>
                    @foreach ($patients as $p)
                        <option value="{{ $p->id }}" @selected(old('patient_id', $selected) == $p->id)>{{ $p->name }}{{ $p->cpf_last4 ? ' · CPF final '.$p->cpf_last4 : '' }}</option>
                    @endforeach
                </select>
                <a class="btn" href="{{ route('gv.patients.create', ['voltar' => 'caso']) }}">+ Cadastrar paciente</a>
            </div>
        </div>
        @error('patient_id')<p class="error">{{ $message }}</p>@enderror
        <label class="field"><span>Título do caso</span>
            <input class="input" name="title" value="{{ old('title') }}" required maxlength="160" placeholder="Ex.: Avaliação panorâmica" autocomplete="off"></label>
        @error('title')<p class="error">{{ $message }}</p>@enderror
        <label class="field"><span>Pergunta clínica (opcional)</span>
            <textarea class="input" name="clinical_question" rows="3" maxlength="2000" placeholder="Ex.: dor no 36">{{ old('clinical_question') }}</textarea></label>
        <p class="hint">Não escreva nome, CPF ou contatos aqui. Identificadores são removidos antes da análise.</p>
        <div class="form-foot">
            <a class="btn" href="{{ route('gv.patients.index') }}">Voltar aos casos</a>
            <button class="btn btn-primary" type="submit">Salvar e enviar exame →</button>
        </div>
    </form>
@endsection
