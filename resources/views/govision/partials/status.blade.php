@php
    $map = ['draft' => ['Rascunho', 'pill'], 'processing' => ['Processando', 'pill'], 'in_review' => ['Em revisão', 'pill pill-brand'], 'reviewed' => ['Revisado', 'pill pill-gray']];
    [$t, $cls] = $map[$status] ?? [$status, 'pill'];
@endphp
<span class="{{ $cls }}">{{ $t }}</span>
