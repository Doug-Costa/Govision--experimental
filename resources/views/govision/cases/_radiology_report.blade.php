{{-- Relatório radiográfico estruturado (rascunho da IA, sujeito a revisão). --}}
<section class="card radiology-report">
    <h2 class="card-title">Relatório radiográfico descritivo</h2>
    @if ($report['conflicts'] ?? [])
        <div class="notice warn"><strong>Inconsistências para conferir</strong>
            <ul>@foreach ($report['conflicts'] as $c)<li>{{ $c }}</li>@endforeach</ul></div>
    @endif
    <h3>Dentes presentes e não identificados</h3>
    <dl class="teeth-grid">
        <dt>Com aspecto de erupcionados</dt><dd>{{ $report['teeth_present'] ? implode(', ', $report['teeth_present']) : '—' }}</dd>
        <dt>Não identificados no campo</dt><dd>{{ $report['teeth_not_identified'] ? implode(', ', $report['teeth_not_identified']) : '—' }}</dd>
    </dl>
    @if ($report['teeth_notes'])<p>{{ $report['teeth_notes'] }}</p>@endif
    @if ($report['dental_periapical'])<h3>Achados dentários e periapicais</h3><p>{{ $report['dental_periapical'] }}</p>@endif
    @if ($report['periodontium'])<h3>Tecidos de suporte</h3><p>{{ $report['periodontium'] }}</p>@endif
    @if ($report['adjacent_structures'])
        <h3>Estruturas anatômicas adjacentes</h3>
        <table class="structures">
            @foreach ($report['adjacent_structures'] as $a)<tr><th>{{ $a['structure'] }}</th><td>{{ $a['observation'] }}</td></tr>@endforeach
        </table>
    @endif
    @if ($report['priorities'])
        <h3>Prioridades para conferência clínica</h3>
        <ul>@foreach ($report['priorities'] as $p)<li>{{ $p }}</li>@endforeach</ul>
    @endif
    <p class="muted small">Esta análise auxilia na triagem e deve ser validada clinicamente por um cirurgião-dentista, com acesso ao exame original e aos dados clínicos do paciente.</p>
</section>
