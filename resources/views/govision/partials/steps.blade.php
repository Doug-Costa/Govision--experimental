<ol class="steps" aria-label="Etapas">
    @foreach (['case' => 'Paciente e caso', 'upload' => 'Enviar exame', 'process' => 'Processar'] as $k => $label)
        <li class="step {{ $k === $current ? 'is-current' : '' }}" @if ($k === $current) aria-current="step" @endif>{{ $label }}</li>
    @endforeach
</ol>
