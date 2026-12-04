@if (! $compact && $case->status !== 'reviewed' && $run->visual_reviewed && $run->evidence_status !== 'unavailable')
    <form method="post" action="{{ route('gv.analyses.retry', $run) }}" class="inline plan-refresh">@csrf
        <input type="hidden" name="refresh" value="1">
        <button class="btn btn-sm" type="submit">Gerar o plano de novo com os achados revisados</button>
        <span class="muted small">Achados rejeitados ficam de fora; correções entram na consulta.</span>
    </form>
@endif
@if ($case->status !== 'reviewed' && in_array(\App\GoVision\ClinicalInput::planState($run), ['stale', 'unverified'], true))
    <p class="pill pill-warn small">Gerado para achados anteriores às últimas correções</p>
@endif
@php($sectionTitles =['evidence' => 'Síntese da literatura', 'complementary_evaluation' => 'Avaliação complementar', 'treatment_context' => 'Plano de tratamento'])
@if ($run->evidence_status === 'unavailable')
    <div class="notice">
        <p>{{ \App\GoVision\Messages::for('EVIDENCE_UNAVAILABLE')['message'] }}</p>
        <form method="post" action="{{ route('gv.analyses.retry', $run) }}">@csrf<button class="btn btn-sm" type="submit">Tentar somente a busca</button></form>
    </div>
@elseif (! $evidence || $run->evidence_status === 'no_relevant_sources')
    <p class="empty">{{ \App\GoVision\Messages::for('NO_RELEVANT_SOURCES')['message'] }}</p>
@else
    @if ($evidence['summary'])<p>{{ $evidence['summary'] }}</p>@endif
    @foreach ($evidence['items'] as $item)
        <div class="evidence-item">
            <span class="muted small">{{ $sectionTitles[$item['section']] ?? '' }}</span>
            <h3>{{ $item['title'] ?? '' }}</h3>
            @unless ($compact)<div class="plan-body">{{ \App\GoVision\PlanRenderer::html($item['text'], $evidence, $run) }}</div>@endunless
        </div>
    @endforeach
    @if (! $compact && $evidence['references'])
        <h3 class="section-title">Referências</h3>
        <ol class="refs">
            @foreach ($evidence['references'] as $ref)
                <li id="ref-{{ substr($ref['id'], 1) }}"><a href="{{ \App\GoVision\PlanRenderer::articleUrl($ref['access_url']) }}" target="_blank" rel="noopener">{{ $ref['title'] }} ↗</a>
                    <span class="muted small">{{ $ref['authors'] ?? '' }} {{ $ref['publication'] ?? '' }} {{ $ref['year'] ?? '' }} {{ $ref['locator'] ?? '' }}
                        · ID {{ $ref['catalog_id'] }}</span></li>
            @endforeach
        </ol>
    @endif
    @foreach ($evidence['limitations'] as $l)<p class="muted small">{{ $l }}</p>@endforeach
@endif
