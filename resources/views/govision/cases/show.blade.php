@extends('govision.layouts.app')
@section('title', $case->title)
@section('body_class', 'wide')
@php
    $statusLabel = ['in_review' => 'Em revisão', 'reviewed' => 'Revisado'][$case->status] ?? 'Rascunho';
    // Revisadas e sugeridas pela IA (estas em outro estilo, até o revisor confirmar).
    $marks = collect($run->annotations ?? [])->filter(fn ($a) => in_array($a['review_status'] ?? null, ['reviewed', 'suggested'], true))->values();
    $suggested = $marks->where('review_status', 'suggested')->keyBy('finding_id');
    $evidence = $run->evidence;
    $categories = ['lesion' => 'Cárie extensa, lesão apical, reabsorção ou fratura', 'position' => 'Posição, inclusão ou erupção', 'restorative' => 'Restauração, endodontia ou prótese', 'support' => 'Periodonto, seios maxilares ou ATM', 'other' => 'Outro'];
    $sealed = $case->status === 'reviewed';
    $total = count($visual['findings']);
    $pending = $total - count($reviewed);
    $lastSnapshot = \App\GoVision\Review::latestSnapshot($run);
    $markByFinding = $marks->keyBy('finding_id');
    $laterality = ['marked' => 'lateralidade confirmada pelo marcador', 'presumed' => 'lateralidade presumida', 'unknown' => 'lateralidade indeterminada'][$visual['laterality']] ?? '';
@endphp
@section('content')
    @include('govision.partials.lightbox')
    @include('govision.partials.crumbs', ['here' => 'Pacientes e casos'])
    <div class="page-head">
        <div><h1>{{ $case->title }}</h1>
            <p class="muted">{{ $case->patient->name }} · Panorâmica 2D · {{ $statusLabel }}</p></div>
        <div class="actions">
            <a class="btn" href="{{ route('gv.patients.show', $case->patient_id) }}">Ver ficha do paciente</a>
            <a class="btn" href="{{ route('gv.cases.studio', $case) }}">Studio do caso</a>
            <a class="btn" href="{{ route('gv.cases.timeline', $case) }}">Linha do tempo e arquivos</a>
            <a class="btn" href="{{ route('gv.cases.phases', $case) }}">Fases e memória</a>
            @if ($sealed)
                <form method="post" action="{{ route('gv.cases.reopen', $case) }}">@csrf
                    <button class="btn" type="submit">Reabrir revisão</button></form>
                <a class="btn btn-primary" href="{{ route('gv.cases.report', $case) }}" target="_blank" rel="noopener">Ver relatório selado</a>
            @else
                <form method="post" action="{{ route('gv.cases.conclude', $case) }}">@csrf
                    <input type="hidden" name="version" value="{{ $run->review_version }}">
                    <button class="btn btn-primary" type="submit" @disabled($pending > 0)
                        title="{{ $pending > 0 ? 'Decida todos os achados antes de concluir' : 'Concluir e selar esta versão' }}">Concluir revisão{{ $pending > 0 ? ' ('.$pending.' pendente'.($pending > 1 ? 's' : '').')' : '' }}</button></form>
            @endif
        </div>
    </div>

    @if ($errors->has('review'))<div class="notice warn" role="alert">{{ $errors->first('review') }}</div>@endif
    @if (session('status'))<div class="notice" role="status"><p>{{ session('status') }}</p></div>@endif
    @php($planState = $sealed ? null : \App\GoVision\ClinicalInput::planState($run))
    @if (in_array($planState, ['stale', 'unverified'], true))
        <div class="notice warn plan-stale" role="status" data-plan-state="{{ $planState }}">
            <p><strong>Plano desatualizado.</strong>
                {{ $planState === 'stale' ? 'Os achados mudaram depois que o plano foi gerado.' : 'Este plano é anterior ao controle de correspondência e não dá para confirmar para quais achados foi gerado.' }}
                Ele não será selado como atual.</p>
            <div class="inline">
                <form method="post" action="{{ route('gv.analyses.retry', $run) }}">@csrf<input type="hidden" name="refresh" value="1">
                    <button class="btn btn-sm btn-primary" type="submit">Gerar o plano de novo com os achados revisados</button></form>
                @if ($pending === 0)
                    <form method="post" action="{{ route('gv.cases.conclude', $case) }}">@csrf
                        <input type="hidden" name="version" value="{{ $run->review_version }}"><input type="hidden" name="omit_plan" value="1">
                        <button class="btn btn-sm" type="submit">Concluir sem o plano antigo</button></form>
                @endif
            </div>
        </div>
    @endif
    @if ($sealed && $lastSnapshot)
        <p class="muted small">Versão selada v{{ $lastSnapshot['version'] }} por {{ $lastSnapshot['reviewer']['name'] }} em {{ \Illuminate\Support\Carbon::parse($lastSnapshot['sealed_at'])->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}.</p>
    @endif

    <div class="tabs" role="tablist" data-tabs>
        <button role="tab" class="tab is-active" aria-selected="true" data-tab="exam">Exame e achados</button>
        <button role="tab" class="tab" aria-selected="false" data-tab="evidence">Plano de tratamento</button>
        <button role="tab" class="tab" aria-selected="false" data-tab="files">Arquivos</button>
        <button role="tab" class="tab" aria-selected="false" data-tab="history">Histórico</button>
    </div>

    <div class="review-grid" data-panel="exam">
        <div class="main-col">
        <section class="card viewer-card">
            <div class="card-head">
                <h2 class="card-title">Radiografia panorâmica</h2>
                <div class="inline">
                    <label class="check"><input type="checkbox" checked data-toggle-marks> Marcações</label>
                    <button class="btn btn-sm" type="button" data-zoom="-1" aria-label="Diminuir zoom">−</button>
                    <span class="small" data-zoom-label>100%</span>
                    <button class="btn btn-sm" type="button" data-zoom="1" aria-label="Aumentar zoom">+</button>
                    <button class="btn btn-sm" type="button" data-fullscreen aria-label="Expandir a imagem">⤢ Expandir</button>
                </div>
            </div>
            <div class="editor-bar" data-editor hidden role="region" aria-label="Ajuste da marcação">
                <div class="editor-head"><strong>Ajustando: <span data-editor-title></span></strong>
                    <button class="btn btn-sm" type="button" data-editor-cancel>Cancelar</button></div>
                <div class="editor-cats" role="radiogroup" aria-label="Tipo do achado">
                    @foreach ($categories as $k => $label)
                        <button type="button" class="cat-chip" role="radio" data-editor-cat="{{ $k }}"><span class="dot cat-{{ $k }}"></span>{{ $label }}</button>
                    @endforeach
                </div>
                <p class="muted small">Clique na imagem para mover o ponto · arraste o ponto ou o rótulo · setas do teclado ajustam o ponto (Shift + setas: rótulo).</p>
                <div class="inline"><button class="btn btn-primary" type="button" data-editor-save>Confirmar posição e aprovar</button>
                    <span class="place-error" data-editor-error hidden></span></div>
            </div>
            <div class="viewer" data-viewer data-version="{{ $run->review_version }}" tabindex="0" aria-label="Radiografia com marcações">
                <button class="btn btn-sm viewer-close" type="button" data-fullscreen-close hidden aria-label="Fechar">✕ Fechar</button>
                <div class="viewer-stage" data-stage>
                    <img src="{{ route('gv.files.original', $exam) }}" alt="Panorâmica do caso" draggable="false">
                    <div class="marks" data-marks>
                        {{-- Dados das marcações; o app.js desenha setas e rótulos em SVG. --}}
                        @foreach ($marks as $m)
                            <span class="mark {{ $m['review_status'] === 'suggested' ? 'is-suggested' : '' }}" hidden
                                data-x="{{ $m['coords']['x'] }}" data-y="{{ $m['coords']['y'] }}" data-r="{{ $m['coords']['r'] }}"
                                data-cat="{{ $m['category'] ?? 'other' }}" data-label="{{ $m['label'] }}" data-finding="{{ $m['finding_id'] }}"
                                @isset($m['coords']['lx']) data-lx="{{ $m['coords']['lx'] }}" data-ly="{{ $m['coords']['ly'] }}" @endisset></span>
                        @endforeach
                    </div>
                </div>
            </div>
                            <ul class="legend" aria-label="Legenda das marcações">
                    <li><span class="dot cat-position"></span>Posição, inclusão ou erupção</li>
                    <li><span class="dot cat-restorative"></span>Restauração, endodontia ou prótese</li>
                    <li><span class="dot cat-lesion"></span>Cárie extensa, lesão apical, reabsorção ou fratura</li>
                    <li><span class="dot cat-support"></span>Periodonto, seios maxilares ou ATM</li>
                </ul>
            <p class="muted small">Leitura visual em rascunho · FDI · {{ $laterality }}@if ($suggested->isNotEmpty()) · <span class="legend-suggested">rótulos tracejados com "IA" são sugestões: confirme ou reposicione</span>@endif @if ($exam->is_sample) · exemplo com marcação preparada @endif</p>
        </section>

        @if ($visual['report'] ?? null)
            @include('govision.cases._radiology_report', ['report' => $visual['report']])
        @endif
        </div>
        <aside class="side">
            <section class="card">
                <h2 class="card-title">Achados para revisar</h2>
                @if ($total)<p class="review-count {{ $pending ? '' : 'is-done' }}">{{ $total - $pending }} de {{ $total }} achados decididos</p>@endif
                @if ($visual['limitations'])
                    <ul class="limits">@foreach ($visual['limitations'] as $l)<li>{{ $l }}</li>@endforeach</ul>
                @endif
                @forelse ($visual['findings'] as $f)
                    @php($state = $reviewed[$f['id']] ?? null)
                    @php($hint = $state ? null : $suggested->get($f['id']))
                    <article class="finding {{ $state ? 'is-reviewed' : '' }} {{ $state === 'rejected' ? 'is-rejected' : '' }}" id="achado-{{ $f['id'] }}">
                        <span class="dot cat-{{ $f['category'] ?? 'other' }}"></span>
                        <span class="pill {{ $state ? 'pill-gray' : 'pill-brand' }}">{{ $state ? \App\GoVision\Review::LABELS[$state] : ($hint ? 'Marcação sugerida' : 'A decidir') }}@if (($f['teeth'] ?? '') !== '') · {{ $f['teeth'] }}@elseif ($f['fdi']) · Dente {{ $f['fdi'] }}@endif</span>
                        <h3>{{ $f['label'] }}</h3>
                        @if ($f['description'])<p>{{ $f['description'] }}</p>@endif
                        @if ($f['review_question'] ?? '')<p class="muted small">{{ $f['review_question'] }}</p>@endif
                        @if ($state === 'rejected' && ($f['review_note'] ?? ''))<p class="muted small">Motivo: {{ $f['review_note'] }}</p>@endif
                        @unless ($sealed)
                            <div class="inline">
                                @if ($state !== 'rejected')
                                    @php($mk = $markByFinding->get($f['id']))
                                    @unless ($state)
                                        <form method="post" action="{{ route('gv.analyses.review', [$run, $f['id']]) }}">@csrf
                                            <input type="hidden" name="version" value="{{ $run->review_version }}">
                                            <button class="btn btn-primary btn-sm" type="submit">{{ $hint ? 'Aprovar como está' : 'Aprovar sem marcação' }}</button></form>
                                    @endunless
                                    <button class="btn btn-sm" type="button" data-edit-finding="{{ $f['id'] }}"
                                        data-url="{{ route('gv.analyses.review', [$run, $f['id']]) }}"
                                        data-label="{{ ($f['teeth'] ?? '') !== '' ? $f['teeth'] : ($f['fdi'] ?? $f['id']) }}" data-title="{{ $f['label'] }}"
                                        data-cat="{{ $f['category'] ?? 'other' }}"
                                        @if ($mk) data-x="{{ $mk['coords']['x'] }}" data-y="{{ $mk['coords']['y'] }}" @isset($mk['coords']['lx']) data-lx="{{ $mk['coords']['lx'] }}" data-ly="{{ $mk['coords']['ly'] }}" @endisset @endif
                                        >{{ $state ? 'Ajustar marcação' : 'Ajustar e aprovar' }}</button>
                                @endif
                            </div>
                            <details class="finding-edit"><summary>Corrigir</summary>
                                <form method="post" action="{{ route('gv.analyses.edit', [$run, $f['id']]) }}" class="form">@csrf
                                    <input type="hidden" name="version" value="{{ $run->review_version }}">
                                    <label class="field"><span>Descrição curta</span><input class="input" name="label" required maxlength="200" value="{{ $f['label'] ?? '' }}"></label>
                <div class="inline">
                    <label class="field"><span>Dente FDI</span><input class="input input-sm" name="fdi" maxlength="2" inputmode="numeric" value="{{ $f['fdi'] ?? '' }}" placeholder="ex.: 36"></label>
                    <label class="field"><span>Rótulo (dente ou faixa)</span><input class="input input-sm" name="teeth" maxlength="24" value="{{ $f['teeth'] ?? '' }}" placeholder="ex.: 34–36"></label>
                </div>
                <label class="field"><span>Categoria</span><select class="input" name="category">
                    @foreach ($categories as $k => $label)<option value="{{ $k }}" @selected(($f['category'] ?? 'other') === $k)>{{ $label }}</option>@endforeach
                </select></label>
                <label class="field"><span>Observação</span><textarea class="input" name="description" maxlength="600" rows="3">{{ $f['description'] ?? '' }}</textarea></label>
                                    <button class="btn btn-primary btn-sm" type="submit">Salvar correção</button>
                                </form>
                            </details>
                            @if ($state !== 'rejected')
                                <details class="finding-edit"><summary>Rejeitar</summary>
                                    <form method="post" action="{{ route('gv.analyses.reject', [$run, $f['id']]) }}" class="form">@csrf
                                        <input type="hidden" name="version" value="{{ $run->review_version }}">
                                        <label class="field"><span>Motivo (opcional)</span><input class="input" name="reason" maxlength="300" placeholder="ex.: sobreposição, não confirmado"></label>
                                        <button class="btn btn-sm" type="submit">Rejeitar achado</button>
                                    </form>
                                </details>
                            @endif
                        @endunless
                    </article>
                @empty
                    <p class="empty">A IA não apontou achado localizado nesta imagem. Inclua abaixo o que for observado na revisão.</p>
                @endforelse
                @unless ($sealed)
                    @php($f = [])
                    <details class="finding-edit add-finding"><summary>+ Incluir achado</summary>
                        <form method="post" action="{{ route('gv.analyses.add', $run) }}" class="form">@csrf
                            <input type="hidden" name="version" value="{{ $run->review_version }}">
                            <label class="field"><span>Descrição curta</span><input class="input" name="label" required maxlength="200" value="{{ $f['label'] ?? '' }}"></label>
                <div class="inline">
                    <label class="field"><span>Dente FDI</span><input class="input input-sm" name="fdi" maxlength="2" inputmode="numeric" value="{{ $f['fdi'] ?? '' }}" placeholder="ex.: 36"></label>
                    <label class="field"><span>Rótulo (dente ou faixa)</span><input class="input input-sm" name="teeth" maxlength="24" value="{{ $f['teeth'] ?? '' }}" placeholder="ex.: 34–36"></label>
                </div>
                <label class="field"><span>Categoria</span><select class="input" name="category">
                    @foreach ($categories as $k => $label)<option value="{{ $k }}" @selected(($f['category'] ?? 'other') === $k)>{{ $label }}</option>@endforeach
                </select></label>
                <label class="field"><span>Observação</span><textarea class="input" name="description" maxlength="600" rows="3">{{ $f['description'] ?? '' }}</textarea></label>
                            <button class="btn btn-primary btn-sm" type="submit">Incluir</button>
                            <p class="muted small">Depois de incluir, use "Posicionar" para marcar na imagem.</p>
                        </form>
                    </details>
                @endunless
            </section>
            <section class="card">
                <h2 class="card-title">Plano de tratamento · acervo DentalGO</h2>
                @include('govision.cases._evidence', ['compact' => true])
            </section>
        </aside>
    </div>

    <div class="card" data-panel="evidence" hidden>
        <h2 class="card-title">Plano de tratamento · acervo DentalGO</h2>
        @include('govision.cases._evidence', ['compact' => false])
    </div>

    <div class="card" data-panel="files" hidden>
        <h2 class="card-title">Arquivos do caso</h2>
        <p class="muted small">Exames, fotos e informações de outras datas ficam em <a href="{{ route('gv.cases.timeline', $case) }}">Linha do tempo e arquivos</a>.</p>
        <div class="thumbs">
            <a class="thumb" href="{{ route('gv.files.original', $exam) }}" data-lightbox="caso" data-caption="Exame #{{ $exam->id }} · original">
                <img src="{{ route('gv.files.original', $exam) }}" alt="Original" loading="lazy"><span>Original (exame atual)</span></a>
            <a class="thumb" href="{{ route('gv.files.annotated', $run) }}" data-lightbox="caso" data-caption="Exame #{{ $exam->id }} · anotada (marcações aprovadas)">
                <img src="{{ route('gv.files.annotated', $run) }}" alt="Anotada" loading="lazy"><span>Anotada (aprovadas)</span></a>
            @foreach ($exams as $e)
                @continue($e->id === $exam->id)
                <a class="thumb" href="{{ route('gv.files.original', $e) }}" data-lightbox="caso" data-caption="Exame #{{ $e->id }} · {{ $e->created_at->format('d/m/Y H:i') }}">
                    <img src="{{ route('gv.files.original', $e) }}" alt="Exame anterior" loading="lazy"><span>Exame #{{ $e->id }} · anterior</span></a>
            @endforeach
        </div>
        <div class="inline"><a class="btn" href="{{ route('gv.cases.report', $case) }}" target="_blank" rel="noopener">Ver relatório</a></div>
        <h3 class="section-title">Exames deste caso</h3>
        @foreach ($exams as $e)
            @php($r = $e->runs->first())
            <div class="row"><div><strong>Exame #{{ $e->id }}</strong>
                <div class="muted small">{{ $e->created_at->format('d/m/Y H:i') }} · {{ $e->width }}×{{ $e->height }} · {{ $r?->code ?? $r?->status }}</div></div>
                <a class="btn btn-sm" href="{{ route('gv.files.original', $e) }}" data-lightbox="caso" data-caption="Exame #{{ $e->id }}">Abrir</a></div>
        @endforeach
    </div>

    <div class="card" data-panel="history" hidden>
        <h2 class="card-title">Histórico</h2>
        @php($labels = ['case_created' => 'Caso criado', 'exam_uploaded' => 'Exame enviado', 'input_rejected' => 'Imagem recusada na triagem', 'finding_reviewed' => 'Achado aprovado/posicionado', 'finding_corrected' => 'Achado corrigido', 'finding_rejected' => 'Achado rejeitado', 'finding_added' => 'Achado incluído', 'review_concluded' => 'Revisão concluída e selada', 'review_reopened' => 'Revisão reaberta', 'analysis_reconciled' => 'Análise recuperada após falha', 'item_attached' => 'Arquivo incluído no caso', 'item_metadata_updated' => 'Dados de arquivo corrigidos'])
        <ul class="timeline">
            @foreach ($events as $ev)
                <li><span class="muted small">{{ $ev->created_at->format('d/m/Y H:i') }}</span> {{ $labels[$ev->kind] ?? $ev->kind }}@if (isset($ev->data['version'])) (versão {{ $ev->data['version'] }})@endif</li>
            @endforeach
        </ul>
    </div>
@endsection
