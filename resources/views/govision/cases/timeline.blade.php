@extends('govision.layouts.app')
@section('title', $case->title.' · linha do tempo')
@section('body_class', 'wide')
@php
    $mods = \App\Models\GoVision\Exam::MODALITIES;
    $views = \App\Models\GoVision\Exam::VIEWS;
    $regions = \App\Models\GoVision\Exam::REGIONS;
    $lats = \App\Models\GoVision\Exam::LATERALITY;
    $filtered = array_filter($filters) !== [];
    $results = session('attach_results', []);
@endphp
@section('content')
    @include('govision.partials.lightbox')
    @include('govision.partials.crumbs', ['here' => 'Linha do tempo'])
    <div class="page-head">
        <div><h1>{{ $case->title }}</h1>
            <p class="muted">{{ $case->patient->name }} · {{ $total }} {{ $total === 1 ? 'arquivo' : 'arquivos' }} no caso</p></div>
        <div class="actions">
            <a class="btn" href="{{ route('gv.patients.show', $case->patient_id) }}">Ver ficha do paciente</a>
            <a class="btn" href="{{ route('gv.cases.studio', $case) }}">Studio do caso</a>
            <a class="btn" href="{{ route('gv.cases.phases', $case) }}">Fases e memória</a>
            <a class="btn" href="{{ route('gv.cases.volumes', $case) }}">Volumes 3D</a>
            @if ($analysisExam)
                <a class="btn btn-primary" href="{{ route('gv.cases.show', $case) }}">Abrir avaliação atual</a>
            @else
                <a class="btn btn-primary" href="{{ route('gv.cases.upload', $case) }}">Analisar uma panorâmica</a>
            @endif
        </div>
    </div>

    @if (session('status'))<div class="notice" role="status"><p>{{ session('status') }}</p></div>@endif
    @if ($errors->any())<div class="notice warn" role="alert">@foreach ($errors->all() as $err)<p>{{ $err }}</p>@endforeach</div>@endif
    @if ($results)
        <div class="card" role="status">
            <h2 class="card-title">Resultado do envio</h2>
            @foreach ($results as $r)
                <div class="row"><div><strong>{{ $r['file'] ?: 'Arquivo' }}</strong>
                    <div class="small {{ $r['ok'] ? 'muted' : 'error' }}">{{ $r['ok'] ? 'Anexado'.(($r['created'] ?? true) ? '' : ' (já estava no caso)').' · '.$r['message'] : $r['message'] }}</div></div></div>
            @endforeach
            <p class="muted small">Os arquivos válidos ficaram no caso. Reenvie apenas os que falharam.</p>
        </div>
    @endif

    <div class="tabs" role="tablist" data-tabs>
        <button role="tab" class="tab is-active" aria-selected="true" data-tab="gallery">Exames e fotos</button>
        <button role="tab" class="tab" aria-selected="false" data-tab="timeline">Linha do tempo</button>
        <button role="tab" class="tab" aria-selected="false" data-tab="notes" id="informacoes">Informações clínicas ({{ $notes->count() }})</button>
        <button role="tab" class="tab" aria-selected="false" data-tab="add">Adicionar ao caso</button>
    </div>

    <div class="card" data-panel="gallery">
        <form method="get" action="{{ route('gv.cases.timeline', $case) }}" class="inline" aria-label="Filtrar arquivos">
            <label class="field"><span>Tipo</span><select class="input input-sm" name="tipo">
                <option value="">Todos</option>
                @foreach ($mods as $k => $label)<option value="{{ $k }}" @selected($filters['tipo'] === $k)>{{ $label }}</option>@endforeach
            </select></label>
            <label class="field"><span>Adquirido de</span><input class="input input-sm" type="date" name="de" value="{{ $filters['de'] }}"></label>
            <label class="field"><span>até</span><input class="input input-sm" type="date" name="ate" value="{{ $filters['ate'] }}"></label>
            <label class="field"><span>Região ou dentes</span><input class="input input-sm" name="regiao" maxlength="40" value="{{ $filters['regiao'] }}" placeholder="ex.: 36"></label>
            <button class="btn btn-sm" type="submit">Filtrar</button>
            @if ($filtered)<a class="btn btn-sm" href="{{ route('gv.cases.timeline', $case) }}">Limpar</a>@endif
        </form>
        @if ($filtered && ($filters['de'] || $filters['ate']))<p class="muted small">O filtro de período usa a data de aquisição; arquivos sem data não aparecem nele.</p>@endif
        @if ($total >= 2)
            <form method="get" action="{{ route('gv.cases.compare', $case) }}" id="compare-form" class="inline compare-bar">
                <span class="small">Marque dois arquivos e</span>
                <button class="btn btn-sm btn-primary" type="submit">Comparar exames</button>
                <label class="check small"><input type="checkbox" name="modo" value="contexto"> leitura complementar (modalidades diferentes)</label>
            </form>
        @endif

        @forelse ($items as $e)
            @php($run = $e->runs->first())
            <article class="row gallery-row" id="arquivo-{{ $e->id }}">
                <a class="thumb" href="{{ route('gv.files.original', $e) }}" data-lightbox="galeria"
                   data-caption="#{{ $e->id }} · {{ $e->modalityLabel() }} · {{ $e->acquiredLabel() }}{{ $e->regionLabel() ? ' · '.$e->regionLabel() : '' }}">
                    <img src="{{ route('gv.files.original', $e) }}" alt="{{ $e->modalityLabel() }} #{{ $e->id }}" loading="lazy"></a>
                <div>
                    @if ($total >= 2)<label class="check small compare-pick"><input type="checkbox" name="sel[]" value="{{ $e->id }}" form="compare-form"> comparar</label>@endif
                    <strong>{{ $e->modalityLabel() }}</strong> <span class="muted small">#{{ $e->id }}</span>
                    @if ($analysisExam && $analysisExam->id === $e->id)<span class="pill pill-brand">Avaliação atual</span>@endif
                    <div class="muted small">
                        Aquisição: {{ $e->acquiredLabel() }} · Enviado em {{ $e->created_at->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}
                        @if ($e->regionLabel()) · {{ $e->regionLabel() }}@endif
                        @if ($e->laterality) · {{ $lats[$e->laterality] ?? '' }}@endif
                        @if ($e->viewLabel()) · Vista {{ mb_strtolower($e->viewLabel()) }}@endif
                    </div>
                    @if ($e->description)<div class="small">{{ $e->description }}</div>@endif
                    @if ($e->modality !== 'panoramic' && $contextPano)
                        <a class="small" href="{{ route('gv.cases.compare', [$case, 'a' => $contextPano->id, 'b' => $e->id, 'modo' => 'contexto']) }}">Ver ao lado da panorâmica #{{ $contextPano->id }}</a>
                    @endif
                    @if ($e->isDicom())
                        <div class="small"><span class="pill pill-dicom">DICOM {{ $e->dicom['modality'] ?? '' }}</span>
                            <a href="{{ route('gv.cases.viewer', [$case, $e->id]) }}">Abrir no visualizador e marcar</a></div>
                    @endif
                    <div class="small">
                        @if ($run)
                            Análise: {{ ['ready_for_review' => 'pronta para revisão', 'rejected' => 'imagem recusada na triagem'][$run->status] ?? $run->status }}
                        @elseif ($e->analyzable())
                            <span class="pill pill-gray">Anexado, sem análise</span>
                        @else
                            <span class="pill pill-gray">Revisão manual disponível</span>
                        @endif
                    </div>
                    <details class="finding-edit"><summary>Corrigir dados</summary>
                        <form method="post" action="{{ route('gv.cases.items.meta', [$case, $e]) }}" class="form">@csrf
                            <div class="inline">
                                <label class="field"><span>Tipo</span><select class="input input-sm" name="modality" @disabled($run !== null)>
                                    @foreach ($mods as $k => $label)<option value="{{ $k }}" @selected($e->modality === $k)>{{ $label }}</option>@endforeach
                                </select></label>
                                @if ($run)<input type="hidden" name="modality" value="{{ $e->modality }}">@endif
                                <label class="field"><span>Data de aquisição</span><input class="input input-sm" type="date" name="acquired_on" value="{{ $e->acquired_on?->format('Y-m-d') }}"></label>
                                <label class="field"><span>Região ou dentes FDI</span><input class="input input-sm" name="region" maxlength="40" value="{{ $e->region }}" placeholder="ex.: 36 ou 34-36"></label>
                                <label class="field"><span>Lado</span><select class="input input-sm" name="laterality"><option value="">Não informado</option>
                                    @foreach ($lats as $k => $label)<option value="{{ $k }}" @selected($e->laterality === $k)>{{ $label }}</option>@endforeach</select></label>
                                @if (isset($views[$e->modality]))
                                    <label class="field"><span>Vista</span><select class="input input-sm" name="view"><option value="">Não informada</option>
                                        @foreach ($views[$e->modality] as $k => $label)<option value="{{ $k }}" @selected($e->view === $k)>{{ $label }}</option>@endforeach</select></label>
                                @endif
                            </div>
                            <label class="field"><span>Descrição (sem dados pessoais)</span><input class="input" name="description" maxlength="200" value="{{ $e->description }}"></label>
                            <button class="btn btn-primary btn-sm" type="submit">Salvar dados</button>
                        </form>
                    </details>
                </div>
            </article>
        @empty
            <p class="empty">{{ $filtered ? 'Nenhum arquivo com esses filtros.' : 'Nenhum arquivo no caso ainda. Use "Adicionar ao caso".' }}</p>
        @endforelse
    </div>

    <div class="card" data-panel="timeline" hidden>
        <h2 class="card-title">Linha do tempo</h2>
        <p class="muted small">Exames aparecem na data de aquisição. Inclusões, análises e selamentos aparecem na data em que ocorreram.</p>
        <ul class="timeline">
            @forelse ($timeline as $row)
                <li><span class="muted small">{{ $row['when'] }}</span>
                    @if (($row['kind'] ?? '') === 'note')<a href="#nota-{{ $row['note']->note_key }}">{{ $row['label'] }}</a>
                    @elseif ($row['exam'])<a href="#arquivo-{{ $row['exam']->id }}">{{ $row['label'] }} (#{{ $row['exam']->id }})</a>@if ($row['exam']->regionLabel()) · {{ $row['exam']->regionLabel() }}@endif
                    @else {{ $row['label'] }}@endif</li>
            @empty
                <li class="muted">Sem registros.</li>
            @endforelse
        </ul>
    </div>

    <div class="card" data-panel="notes" hidden>
        <h2 class="card-title">Informações clínicas</h2>
        <p class="muted small">Sintomas, exame em boca, histórico, procedimentos e objetivo da avaliação. Uma correção cria nova revisão; a anterior continua registrada para as análises que a usaram. Não inclua nome, documento ou contato do paciente.</p>
        @if ($errors->has('note'))<div class="notice warn" role="alert"><p>{{ $errors->first('note') }}</p></div>@endif
        @forelse ($notes as $revs)
            @php($n = $revs->first())
            <article class="row gallery-row" id="nota-{{ $n->note_key }}">
                <div>
                    <strong>{{ $n->categoryLabel() }}</strong>
                    <span class="muted small">· {{ $n->notedLabel() }} · revisão {{ $n->revision }} por {{ $n->author_name }} em {{ $n->created_at->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</span>
                    <p class="note-body">{{ $n->body }}</p>
                    @if ($revs->count() > 1)
                        <details class="finding-edit"><summary>Revisões anteriores ({{ $revs->count() - 1 }})</summary>
                            @foreach ($revs->slice(1) as $old)
                                <div class="note-old"><span class="muted small">Revisão {{ $old->revision }} · {{ $old->categoryLabel() }} · {{ $old->notedLabel() }} · {{ $old->author_name }} em {{ $old->created_at->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</span>
                                    <p class="note-body">{{ $old->body }}</p></div>
                            @endforeach
                        </details>
                    @endif
                    <details class="finding-edit"><summary>Corrigir</summary>
                        <form method="post" action="{{ route('gv.cases.notes.revise', [$case, $n->note_key]) }}" class="form">@csrf
                            <input type="hidden" name="expected_revision" value="{{ $n->revision }}">
                            <div class="inline">
                                <label class="field"><span>Categoria</span><select class="input input-sm" name="category">
                                    @foreach (\App\Models\GoVision\CaseNoteRevision::CATEGORIES as $k => $label)<option value="{{ $k }}" @selected($n->category === $k)>{{ $label }}</option>@endforeach</select></label>
                                <label class="field"><span>Data da informação</span><input class="input input-sm" type="date" name="noted_on" value="{{ $n->noted_on?->format('Y-m-d') }}"></label>
                            </div>
                            <label class="field"><span>Texto</span><textarea class="input" name="body" rows="4" maxlength="{{ \App\Models\GoVision\CaseNoteRevision::BODY_MAX }}" required>{{ $n->body }}</textarea></label>
                            <button class="btn btn-primary btn-sm" type="submit">Salvar como nova revisão</button>
                        </form>
                    </details>
                </div>
            </article>
        @empty
            <p class="empty">Nenhuma informação clínica registrada.</p>
        @endforelse
        <h3 class="section-title">Nova informação</h3>
        <form method="post" action="{{ route('gv.cases.notes.store', $case) }}" class="form">@csrf
            <input type="hidden" name="idempotency_key" value="{{ $noteKey }}">
            <div class="inline">
                <label class="field"><span>Categoria</span><select class="input input-sm" name="category">
                    @foreach (\App\Models\GoVision\CaseNoteRevision::CATEGORIES as $k => $label)<option value="{{ $k }}" @selected(old('category', 'return') === $k)>{{ $label }}</option>@endforeach</select></label>
                <label class="field"><span>Data da informação</span><input class="input input-sm" type="date" name="noted_on" value="{{ old('noted_on') }}"></label>
            </div>
            <label class="field"><span>Texto</span><textarea class="input" name="body" rows="4" maxlength="{{ \App\Models\GoVision\CaseNoteRevision::BODY_MAX }}" required>{{ old('body') }}</textarea></label>
            <button class="btn btn-primary" type="submit">Registrar informação</button>
        </form>
    </div>

    <div class="card" data-panel="add" hidden>
        <h2 class="card-title">Adicionar exames e fotos</h2>
        <p class="muted">Até {{ $batchMax }} arquivos por envio · JPG, PNG ou WebP · até {{ $maxMb }} MB cada. Use somente imagens de teste sem identificação.
            Anexar não inicia análise: a análise automatizada está disponível para panorâmica; os demais tipos ficam para revisão manual.</p>
        <form method="post" action="{{ route('gv.cases.attach', $case) }}" enctype="multipart/form-data" class="form">@csrf
            <input type="hidden" name="batch" value="{{ $batchKey }}">
            @for ($i = 0; $i < $batchMax; $i++)
                @if ($i === 3)<details><summary class="btn btn-sm">Mais arquivos</summary>@endif
                <fieldset class="batch-row">
                    <legend class="small">Arquivo {{ $i + 1 }}</legend>
                    <div class="inline">
                        <label class="field"><span>Arquivo</span><input type="file" name="files[{{ $i }}]" accept="image/jpeg,image/png,image/webp{{ config('govision.dicom.enabled') ? ',.dcm,application/dicom' : '' }}"></label>
                        <label class="field"><span>Tipo</span><select class="input input-sm" name="meta[{{ $i }}][modality]">
                            @if (config('govision.dicom.enabled'))<option value="" @selected(old("meta.$i.modality") === '')>Automático (só DICOM)</option>@endif
                            @foreach ($mods as $k => $label)<option value="{{ $k }}" @selected(old("meta.$i.modality", 'periapical') === $k)>{{ $label }}</option>@endforeach
                        </select></label>
                        <label class="field"><span>Data de aquisição</span><input class="input input-sm" type="date" name="meta[{{ $i }}][acquired_on]" value="{{ old("meta.$i.acquired_on") }}"></label>
                        <label class="field"><span>Região ou dentes FDI</span><input class="input input-sm" name="meta[{{ $i }}][region]" maxlength="40" value="{{ old("meta.$i.region") }}" placeholder="ex.: 36"></label>
                        <label class="field"><span>Lado</span><select class="input input-sm" name="meta[{{ $i }}][laterality]"><option value="">Não informado</option>
                            @foreach ($lats as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</select></label>
                        <label class="field"><span>Vista (fotos)</span><select class="input input-sm" name="meta[{{ $i }}][view]"><option value="">Não informada</option>
                            @foreach ($views as $mod => $opts)<optgroup label="{{ $mods[$mod] }}">@foreach ($opts as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</optgroup>@endforeach
                        </select></label>
                    </div>
                    <label class="field"><span>Descrição (opcional, sem dados pessoais)</span><input class="input" name="meta[{{ $i }}][description]" maxlength="200"></label>
                </fieldset>
                @if ($i === $batchMax - 1)</details>@endif
            @endfor
            <p class="muted small">Sem data de aquisição, o arquivo aparece como "Data não informada". A data de envio é registrada automaticamente.</p>
            <button class="btn btn-primary" type="submit">Anexar ao caso</button>
        </form>
    </div>
@endsection
