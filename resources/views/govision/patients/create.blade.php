@extends('govision.layouts.app')
@section('title', 'Cadastrar paciente')
@section('content')
    @include('govision.partials.crumbs', ['here' => 'Pacientes e casos'])
    <div class="page-head"><div>
        <h1>Cadastrar paciente</h1>
        <p class="muted">Use somente dados fictícios neste demonstrador.</p>
    </div></div>
    <form class="card form" method="post" action="{{ route('gv.patients.store') }}">
        @csrf
        <input type="hidden" name="return_to_case" value="{{ request('voltar') === 'caso' ? 1 : 0 }}">
        <label class="field"><span>Nome do paciente</span>
            <input class="input" name="name" value="{{ old('name') }}" required maxlength="120" placeholder="Ex.: Paciente Demo 02" autocomplete="off"></label>
        @error('name')<p class="error">{{ $message }}</p>@enderror
        <div class="grid-2">
            <label class="field"><span>Telefone (fictício)</span>
                <input class="input" name="phone" value="{{ old('phone') }}" maxlength="30" autocomplete="off"></label>
            <label class="field"><span>Contato adicional</span>
                <input class="input" name="extra_contact" value="{{ old('extra_contact') }}" maxlength="60" autocomplete="off"></label>
            <div>
                <label class="field"><span>E-mail (fictício)</span>
                    <input class="input" type="email" name="email" value="{{ old('email') }}" maxlength="120" placeholder="nome@exemplo.com.br" autocomplete="off"></label>
                @error('email')<p class="error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="field"><span>CPF (fictício)</span>
                    <input class="input" name="cpf" value="{{ old('cpf') }}" maxlength="20" inputmode="numeric" placeholder="000.000.000-00" autocomplete="off"></label>
                @error('cpf')<p class="error">{{ $message }}</p>@enderror
            </div>
        </div>
        <p class="hint">CPFs válidos e e-mails reais são recusados. Os dados ficam criptografados e nunca são enviados para a análise.</p>
        <div class="form-foot">
            <a class="btn" href="{{ url()->previous() }}">Voltar</a>
            <button class="btn btn-primary" type="submit">Salvar paciente →</button>
        </div>
    </form>
@endsection
