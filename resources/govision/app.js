/* GO Vision · DentalGO demonstrador. Sem dependências; compatível com CSP script-src 'self'. */
(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const csrf = () => ($('meta[name="csrf-token"]') || {}).content || '';

  // Mensagens do navegador seguem a tabela do servidor (§3).
  const MSG = {
    UPLOAD_TOO_LARGE: 'O arquivo excede o limite de envio. Confira o tamanho permitido.',
    UPLOAD_INTERRUPTED: 'O envio foi interrompido. Tente enviar a imagem novamente.',
    UPLOAD_UNSUPPORTED_FORMAT: 'Formato incompatível. Envie uma radiografia em JPG, PNG ou WebP.',
  };

  const autofocus = $('[data-autofocus]');
  if (autofocus) autofocus.focus();

  /* ---------- Envio do exame ---------- */
  const up = $('#uploader');
  if (up) {
    const err = $('[data-error]', up);
    const bar = $('[data-progress-bar]', up);
    const prog = $('[data-progress]', up);
    const drop = $('[data-dropzone]', up);
    const input = $('[data-file]', up);
    const maxBytes = Number(up.dataset.maxBytes);
    let busy = false;
    let pending = null; // reenvio do mesmo arquivo reaproveita a chave de idempotência

    const showError = (text) => { err.textContent = text; err.hidden = false; err.focus?.(); };
    const setBusy = (b) => { busy = b; $$('button, input', up).forEach((el) => { el.disabled = b; }); prog.hidden = !b; };
    const newKey = () => (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random()).replace(/[^A-Za-z0-9]/g, '').slice(0, 40);

    const send = (url, file) => {
      if (busy) return;
      err.hidden = true;
      if (file) {
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) return showError(MSG.UPLOAD_UNSUPPORTED_FORMAT);
        if (file.size > maxBytes) return showError(MSG.UPLOAD_TOO_LARGE);
        if (!pending || pending.file !== file) pending = { file, key: newKey() };
      }
      setBusy(true);
      bar.style.width = '0%';
      const xhr = new XMLHttpRequest();
      xhr.open('POST', url);
      xhr.setRequestHeader('X-CSRF-TOKEN', csrf());
      xhr.setRequestHeader('Accept', 'application/json');
      if (file) xhr.setRequestHeader('Idempotency-Key', pending.key);
      xhr.upload.onprogress = (e) => { if (e.lengthComputable) bar.style.width = Math.round((e.loaded / e.total) * 100) + '%'; };
      xhr.onerror = xhr.onabort = xhr.ontimeout = () => { setBusy(false); showError(MSG.UPLOAD_INTERRUPTED); };
      xhr.onload = () => {
        let data = null;
        try { data = JSON.parse(xhr.responseText); } catch (_) { /* 413 do proxy pode vir sem JSON */ }
        if (xhr.status === 202 && data) { window.location.assign(data.processing_url); return; }
        setBusy(false);
        if (xhr.status === 413) return showError(MSG.UPLOAD_TOO_LARGE);
        if (xhr.status === 419 || xhr.status === 401) { window.location.reload(); return; }
        showError((data && data.message) || MSG.UPLOAD_INTERRUPTED);
      };
      const body = new FormData();
      if (file) body.append('image', file);
      xhr.send(body);
    };

    input?.addEventListener('change', () => { if (input.files[0]) send(up.dataset.uploadUrl, input.files[0]); input.value = ''; });
    $('[data-sample]', up)?.addEventListener('click', () => send(up.dataset.sampleUrl, null));
    ['dragenter', 'dragover'].forEach((t) => drop.addEventListener(t, (e) => { e.preventDefault(); drop.classList.add('is-over'); }));
    ['dragleave', 'drop'].forEach((t) => drop.addEventListener(t, (e) => { e.preventDefault(); drop.classList.remove('is-over'); }));
    drop.addEventListener('drop', (e) => { const f = e.dataTransfer?.files?.[0]; if (f) send(up.dataset.uploadUrl, f); });
  }

  /* ---------- Processamento: acompanha o estágio real do servidor ---------- */
  const proc = $('#processing');
  if (proc) {
    // Frases ilustrativas da etapa visual; não representam eventos do modelo (§1.4).
    const PHRASES = {
      1: ['Recebendo o exame…'],
      2: ['Conferindo modalidade e qualidade…', 'Verificando possíveis artefatos na imagem…', 'Localizando regiões anatômicas…', 'Organizando observações para revisão…'],
      3: ['Buscando contexto científico no acervo…', 'Relacionando achados e tópicos…'],
      4: ['Abrindo o caso para revisão…'],
    };
    const TARGET = { 1: 12, 2: 62, 3: 88, 4: 100 };
    const phrase = $('[data-phrase]', proc);
    const label = $('[data-stage-label]', proc);
    const pctEl = $('[data-pct]', proc);
    const bar = $('[data-bar]', proc);
    const notice = $('[data-notice]', proc);
    let stage = 1; let pct = 0; let tick = 0; let done = false; let failures = 0;

    const paint = () => {
      const cap = TARGET[stage] - (stage < 4 ? 2 : 0);
      if (pct < cap) pct = Math.min(cap, pct + Math.max(0.4, (cap - pct) * 0.06));
      pctEl.textContent = Math.round(pct) + '%';
      bar.style.width = pct + '%';
      const list = PHRASES[stage];
      phrase.textContent = list[Math.floor(tick / 4) % list.length];
      label.textContent = 'Etapa ' + stage + ' de 4';
      $$('[data-chip]', proc).forEach((c) => {
        const n = c.dataset.chip === '3b' ? 3.5 : Number(c.dataset.chip);
        c.classList.toggle('is-active', Math.floor(n) === stage);
        c.classList.toggle('is-done', n < stage);
      });
      tick++;
    };
    const poll = async () => {
      if (done) return;
      try {
        const r = await fetch(proc.dataset.statusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.status === 401) { window.location.reload(); return; }
        const s = await r.json();
        if (s.stage && s.stage > stage) { stage = s.stage; pct = Math.max(pct, TARGET[stage - 1] || 0); }
        if (s.terminal) {
          done = true;
          if (s.status === 'ready_for_review') { stage = 4; pct = 100; paint(); setTimeout(() => window.location.assign(s.next_url), 600); return; }
          if (s.notice) { notice.textContent = s.notice.message; notice.hidden = false; }
          setTimeout(() => window.location.assign(s.next_url), 1800);
          return;
        }
        failures = 0;
      } catch (_) {
        failures++;
        if (failures >= 5 && notice) { notice.textContent = 'Conexão instável: tentando acompanhar a análise. O exame está salvo; você pode recarregar a página.'; notice.hidden = false; }
      }
      setTimeout(poll, failures >= 5 ? 5000 : 1500);
    };
    setInterval(paint, 400);
    paint();
    poll();
  }

  /* ---------- Abas ---------- */
  const tabs = $('[data-tabs]');
  if (tabs) {
    $$('[data-tab]', tabs).forEach((t) => t.addEventListener('click', () => {
      $$('[data-tab]', tabs).forEach((o) => { const on = o === t; o.classList.toggle('is-active', on); o.setAttribute('aria-selected', String(on)); });
      $$('[data-panel]').forEach((p) => { p.hidden = p.dataset.panel !== t.dataset.tab; });
    }));
  }

  /* ---------- Visualizador, editor de marcação e tela cheia ---------- */
  const viewer = $('[data-viewer]');
  if (viewer) {
    const card = viewer.closest('.viewer-card');
    const stageEl = $('[data-stage]', viewer);
    const img = $('img', stageEl);
    const marks = $('[data-marks]', viewer);
    const zoomLabel = $('[data-zoom-label]');
    const bar = $('[data-editor]');
    let zoom = 1; let edit = null; let drag = null;

    // Seta + rótulo por marcação (estilo do protótipo). O rótulo fica onde o
    // revisor o colocou ou, sem isso, para fora da arcada; a seta sai da borda
    // do rótulo na direção do ponto (mesma regra do PNG do relatório).
    const NS = 'http://www.w3.org/2000/svg';
    const COLORS = { lesion: '#ff6b6b', position: '#f5c542', restorative: '#5ab4ff', support: '#4ade80', other: '#d4d4d8' };
    const el = (name, attrs, parent) => {
      const n = document.createElementNS(NS, name);
      Object.entries(attrs).forEach(([k, v]) => n.setAttribute(k, String(v)));
      if (parent) parent.appendChild(n);
      return n;
    };
    const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
    const autoLabel = (x, y) => {
      const side = Math.abs(x - 0.5) > 0.22;
      return side ? { lx: x + (x < 0.5 ? -1 : 1) * 0.09, ly: y } : { lx: x, ly: y + (y < 0.55 ? -1 : 1) * 0.16 };
    };
    const edge = (cx, cy, tw, th, px, py) => {
      const dx = px - cx; const dy = py - cy;
      if (Math.abs(dx) < 0.01 && Math.abs(dy) < 0.01) return [cx, cy];
      const t = Math.min(Math.abs(dx) > 0.01 ? (tw / 2) / Math.abs(dx) : Infinity, Math.abs(dy) > 0.01 ? (th / 2) / Math.abs(dy) : Infinity, 1);
      return [cx + dx * t, cy + dy * t];
    };
    const drawMark = (svg, w, h, scale, m) => {
      const color = COLORS[m.cat] || COLORS.other;
      const px = m.x * w; const py = m.y * h;
      const text = m.label + (m.suggested ? ' · IA' : '');
      const tw = (text.length * 7.6 + 16) * scale; const th = 22 * scale;
      const auto = autoLabel(m.x, m.y);
      const lx = clamp((m.lx ?? auto.lx) * w, tw / 2 + 4, w - tw / 2 - 4);
      const ly = clamp((m.ly ?? auto.ly) * h, th / 2 + 4, h - th / 2 - 4);
      const [sx, sy] = edge(lx, ly, tw, th, px, py);
      const g = el('g', { class: m.editing ? 'mark-edit' : '' }, svg);
      el('line', { x1: sx, y1: sy, x2: px, y2: py, stroke: '#000', 'stroke-width': 4 * scale, 'stroke-opacity': 0.55 }, g);
      el('line', { x1: sx, y1: sy, x2: px, y2: py, stroke: color, 'stroke-width': 2 * scale, 'marker-end': `url(#arrow-${m.cat in COLORS ? m.cat : 'other'})` }, g);
      const label = el('g', { class: m.editing ? 'handle handle-label' : '' }, g);
      el('rect', { x: lx - tw / 2, y: ly - th / 2, width: tw, height: th, rx: 5 * scale, fill: '#111827', 'fill-opacity': 0.92,
        stroke: color, 'stroke-width': (m.editing ? 2.4 : 1.6) * scale, 'stroke-dasharray': m.suggested && !m.editing ? `${4 * scale} ${3 * scale}` : 'none' }, label);
      el('text', { x: lx, y: ly + 4.5 * scale, 'text-anchor': 'middle', fill: color, class: 'tag', 'font-size': 13 * scale }, label).textContent = text;
      if (m.editing) {
        // Alças arrastáveis: o ponto (círculo) e o rótulo.
        el('circle', { cx: px, cy: py, r: 16 * scale, fill: color, 'fill-opacity': 0.18, stroke: color, 'stroke-width': 2, 'stroke-dasharray': '3 3' }, g);
        el('circle', { cx: px, cy: py, r: 7 * scale, fill: color, stroke: '#111827', 'stroke-width': 2, class: 'handle handle-point' }, g);
        label.dataset.handle = 'label';
        g.lastChild.dataset.handle = 'point';
      }
    };
    const layout = () => {
      const w = img.clientWidth; const h = img.clientHeight;
      if (!w || !h) return;
      $('svg', marks)?.remove();
      const svg = el('svg', { viewBox: `0 0 ${w} ${h}`, 'aria-hidden': 'true' }, marks);
      const defs = el('defs', {}, svg);
      Object.entries(COLORS).forEach(([cat, color]) => {
        const mk = el('marker', { id: 'arrow-' + cat, viewBox: '0 0 10 10', refX: 9, refY: 5, markerWidth: 7, markerHeight: 7, orient: 'auto-start-reverse' }, defs);
        el('path', { d: 'M0,0 L10,5 L0,10 z', fill: color }, mk);
      });
      const scale = clamp(w / 900, 0.75, 1.6);
      $$('.mark', marks).forEach((m) => {
        if (edit && m.dataset.finding === edit.finding) return; // a versão editável é desenhada abaixo
        drawMark(svg, w, h, scale, {
          x: Number(m.dataset.x), y: Number(m.dataset.y), cat: m.dataset.cat, label: m.dataset.label,
          suggested: m.classList.contains('is-suggested'),
          lx: m.dataset.lx ? Number(m.dataset.lx) : undefined, ly: m.dataset.ly ? Number(m.dataset.ly) : undefined,
        });
      });
      if (edit) drawMark(svg, w, h, scale, { ...edit, editing: true });
    };
    img.complete ? layout() : img.addEventListener('load', layout);
    window.addEventListener('resize', layout);
    $('[data-toggle-marks]')?.addEventListener('change', (e) => marks.classList.toggle('is-hidden', !e.target.checked));
    const setZoom = (z) => {
      zoom = clamp(z, 1, 4);
      stageEl.style.width = (zoom * 100) + '%';
      zoomLabel.textContent = Math.round(zoom * 100) + '%';
      layout();
    };
    $$('[data-zoom]').forEach((b) => b.addEventListener('click', () => setZoom(zoom + Number(b.dataset.zoom) * 0.25)));

    // Tela cheia: o mesmo visualizador em sobreposição, com X e Esc.
    const closeBtn = $('[data-fullscreen-close]', viewer);
    const setFull = (on) => {
      card.classList.toggle('is-fullscreen', on);
      document.body.classList.toggle('has-modal', on);
      closeBtn.hidden = !on;
      requestAnimationFrame(layout);
    };
    $('[data-fullscreen]')?.addEventListener('click', () => setFull(!card.classList.contains('is-fullscreen')));
    closeBtn?.addEventListener('click', () => setFull(false));

    // ---- Editor: ajustar ponto, rótulo e tipo antes de aprovar ----
    const point = (e) => {
      const r = img.getBoundingClientRect();
      return { x: clamp((e.clientX - r.left) / r.width, 0, 1), y: clamp((e.clientY - r.top) / r.height, 0, 1) };
    };
    const paintChips = () => $$('[data-editor-cat]', bar).forEach((c) => {
      const on = c.dataset.editorCat === edit.cat;
      c.classList.toggle('is-active', on); c.setAttribute('aria-checked', String(on));
    });
    const errorEl = $('[data-editor-error]', bar);
    const stopEdit = () => {
      edit = null; drag = null; bar.hidden = true; viewer.classList.remove('is-editing'); errorEl.hidden = true;
      $$('[data-edit-finding].is-active').forEach((b) => b.classList.remove('is-active'));
      layout();
    };
    const startEdit = (b) => {
      const x = b.dataset.x ? Number(b.dataset.x) : 0.5; const y = b.dataset.y ? Number(b.dataset.y) : 0.5;
      const auto = autoLabel(x, y);
      edit = {
        finding: b.dataset.editFinding, url: b.dataset.url, label: b.dataset.label, cat: b.dataset.cat || 'other',
        x, y, lx: b.dataset.lx ? Number(b.dataset.lx) : auto.lx, ly: b.dataset.ly ? Number(b.dataset.ly) : auto.ly,
        placed: Boolean(b.dataset.x),
      };
      $('[data-editor-title]', bar).textContent = b.dataset.label + ' · ' + b.dataset.title;
      bar.hidden = false; viewer.classList.add('is-editing'); errorEl.hidden = true;
      $$('[data-edit-finding].is-active').forEach((o) => o.classList.remove('is-active'));
      b.classList.add('is-active');
      paintChips(); layout();
      (card.classList.contains('is-fullscreen') ? bar : card).scrollIntoView({ behavior: 'smooth', block: 'start' });
      viewer.focus({ preventScroll: true });
    };
    $$('[data-edit-finding]').forEach((b) => b.addEventListener('click', () => startEdit(b)));
    $$('[data-editor-cat]', bar).forEach((c) => c.addEventListener('click', () => { if (!edit) return; edit.cat = c.dataset.editorCat; paintChips(); layout(); }));
    $('[data-editor-cancel]', bar)?.addEventListener('click', stopEdit);

    // Clique na imagem move o ponto (o rótulo acompanha se ainda estava automático).
    marks.addEventListener('pointerdown', (e) => {
      if (!edit) return;
      const handle = e.target.closest('[data-handle]');
      e.preventDefault();
      if (handle) {
        const p = point(e);
        drag = { what: handle.dataset.handle, dx: (handle.dataset.handle === 'label' ? edit.lx : edit.x) - p.x, dy: (handle.dataset.handle === 'label' ? edit.ly : edit.y) - p.y };
      } else {
        const p = point(e); const auto = autoLabel(p.x, p.y);
        Object.assign(edit, { x: p.x, y: p.y, placed: true });
        if (!edit.labelMoved) Object.assign(edit, { lx: auto.lx, ly: auto.ly });
        drag = { what: 'point', dx: 0, dy: 0 };
        layout();
      }
      marks.setPointerCapture?.(e.pointerId);
    });
    marks.addEventListener('pointermove', (e) => {
      if (!edit || !drag) return;
      const p = point(e);
      if (drag.what === 'label') { edit.lx = clamp(p.x + drag.dx, 0, 1); edit.ly = clamp(p.y + drag.dy, 0, 1); edit.labelMoved = true; }
      else { edit.x = clamp(p.x + drag.dx, 0, 1); edit.y = clamp(p.y + drag.dy, 0, 1); edit.placed = true; }
      layout();
    });
    const endDrag = () => { drag = null; };
    marks.addEventListener('pointerup', endDrag);
    marks.addEventListener('pointercancel', endDrag);
    document.addEventListener('keydown', (e) => {
      if (!edit || !e.key.startsWith('Arrow') || e.target.closest('input, textarea, select')) return;
      e.preventDefault();
      const step = e.altKey ? 0.01 : 0.002;
      const d = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] }[e.key];
      if (e.shiftKey) { edit.lx = clamp(edit.lx + d[0], 0, 1); edit.ly = clamp(edit.ly + d[1], 0, 1); edit.labelMoved = true; }
      else { edit.x = clamp(edit.x + d[0], 0, 1); edit.y = clamp(edit.y + d[1], 0, 1); edit.placed = true; }
      layout();
    });
    $('[data-editor-save]', bar)?.addEventListener('click', async () => {
      if (!edit) return;
      const showError = (t) => { errorEl.textContent = t; errorEl.hidden = false; };
      if (!edit.placed) { showError('Clique na imagem para marcar onde está o achado.'); return; }
      const body = new FormData();
      [['x', edit.x], ['y', edit.y], ['lx', edit.lx], ['ly', edit.ly]].forEach(([k, v]) => body.append(k, v.toFixed(4)));
      body.append('category', edit.cat); body.append('version', viewer.dataset.version);
      const btn = $('[data-editor-save]', bar); btn.disabled = true;
      try {
        const res = await fetch(edit.url, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() } });
        const data = await res.json().catch(() => ({}));
        if (res.ok) {
          // Volta ao caso, no achado. Mesmo caminho: só troca o hash e recarrega.
          // Navegação nova (não só o #): o Chrome ignora reload() logo após trocar o hash.
          const u = new URL(data.next_url || window.location.pathname, window.location.href);
          window.location.assign(u.pathname + '?atualizado=' + Date.now() + u.hash);
          return;
        }
        showError(data.message || 'Não foi possível salvar. Tente novamente.');
      } catch (_) { showError('Sem conexão: nada foi salvo. Tente novamente.'); }
      btn.disabled = false;
    });
    document.addEventListener('keydown', (e) => {
      if (e.key !== 'Escape') return;
      if (edit) stopEdit(); else if (card.classList.contains('is-fullscreen')) setFull(false);
    });
  }

  /* ---------- Modal de imagens (galeria) ---------- */
  const lb = $('[data-lightbox-modal]');
  if (lb) {
    const lbImg = $('[data-lb-img]', lb); const stage = $('[data-lb-stage]', lb);
    const cap = $('[data-lb-caption]', lb); const zl = $('[data-lb-zoom-label]', lb); const dl = $('[data-lb-download]', lb);
    let items = []; let idx = 0; let z = 1; let opener = null;
    const show = () => {
      const it = items[idx];
      lbImg.src = it.href; cap.textContent = it.dataset.caption || ''; dl.href = it.href;
      z = 1; lbImg.style.width = ''; lbImg.classList.add('is-fit'); zl.textContent = 'Ajustada';
      $('[data-lb-prev]', lb).hidden = $('[data-lb-next]', lb).hidden = items.length < 2;
    };
    const open = (a) => {
      opener = a;
      const group = a.dataset.lightbox;
      const seen = new Set(); // a mesma imagem pode ter mais de um link: vale a primeira legenda
      items = $$(`[data-lightbox="${group}"]`).filter((x) => !seen.has(x.href) && seen.add(x.href));
      idx = Math.max(0, items.findIndex((x) => x.href === a.href));
      lb.hidden = false; document.body.classList.add('has-modal'); show();
      $('[data-lb-close]', lb).focus();
    };
    const close = () => { lb.hidden = true; document.body.classList.remove('has-modal'); lbImg.removeAttribute('src'); opener?.focus(); };
    const go = (d) => { idx = (idx + d + items.length) % items.length; show(); };
    const zoomBy = (d) => {
      z = clamp(z + d * 0.25, 0.5, 5);
      lbImg.classList.remove('is-fit'); lbImg.style.width = (lbImg.naturalWidth * z) + 'px'; zl.textContent = Math.round(z * 100) + '%';
    };
    $$('[data-lightbox]').forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); open(a); }));
    $('[data-lb-close]', lb).addEventListener('click', close);
    $('[data-lb-prev]', lb).addEventListener('click', () => go(-1));
    $('[data-lb-next]', lb).addEventListener('click', () => go(1));
    $$('[data-lb-zoom]', lb).forEach((b) => b.addEventListener('click', () => zoomBy(Number(b.dataset.lbZoom))));
    $('[data-lb-fit]', lb).addEventListener('click', () => { lbImg.classList.add('is-fit'); lbImg.style.width = ''; z = 1; zl.textContent = 'Ajustada'; });
    lb.addEventListener('click', (e) => { if (e.target === lb || e.target === stage) close(); });
    document.addEventListener('keydown', (e) => {
      if (lb.hidden) return;
      if (e.key === 'Escape') close();
      else if (e.key === 'ArrowLeft') go(-1);
      else if (e.key === 'ArrowRight') go(1);
      else if (e.key === '+' || e.key === '=') zoomBy(1);
      else if (e.key === '-') zoomBy(-1);
    });
  }

  /* ---------- Relatório ---------- */
  $('[data-print]')?.addEventListener('click', () => window.print());
})();

/* ---------- Casca do DentalGO: menu lateral e banner ---------- */
(() => {
  'use strict';
  const toggle = document.querySelector('[data-sidebar-toggle]');
  const backdrop = document.querySelector('[data-sidebar-backdrop]');
  const setMenu = (open) => {
    document.body.classList.toggle('dg-menu-open', open);
    toggle?.setAttribute('aria-expanded', String(open));
    if (backdrop) backdrop.hidden = !open;
  };
  toggle?.addEventListener('click', () => {
    // No desktop o menu fica sempre aberto; o botão recolhe/expande como no portal.
    if (window.matchMedia('(min-width: 901px)').matches) { document.body.classList.toggle('dg-menu-collapsed'); return; }
    setMenu(!document.body.classList.contains('dg-menu-open'));
  });
  backdrop?.addEventListener('click', () => setMenu(false));
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') setMenu(false); });
  // Menu do usuário fecha ao clicar fora.
  document.addEventListener('click', (e) => {
    document.querySelectorAll('details.dg-user[open]').forEach((d) => { if (!d.contains(e.target)) d.removeAttribute('open'); });
  });

  const car = document.querySelector('[data-carousel]');
  if (car) {
    const slides = Array.from(car.querySelectorAll('[data-slide]'));
    const dots = Array.from(car.querySelectorAll('[data-dot]'));
    let i = 0; let timer = null;
    const show = (n) => {
      i = (n + slides.length) % slides.length;
      slides.forEach((s, k) => { s.hidden = k !== i; });
      dots.forEach((d, k) => d.classList.toggle('is-active', k === i));
    };
    const auto = () => { clearInterval(timer); timer = setInterval(() => show(i + 1), 6000); };
    car.querySelector('[data-carousel-prev]')?.addEventListener('click', () => { show(i - 1); auto(); });
    car.querySelector('[data-carousel-next]')?.addEventListener('click', () => { show(i + 1); auto(); });
    dots.forEach((d) => d.addEventListener('click', () => { show(Number(d.dataset.dot)); auto(); }));
    if (slides.length > 1) auto();
  }

  /* ---------- Comparar exames: dois painéis, zoom/arraste independentes ou vinculados ---------- */
  // Este bloco fica no segundo escopo do arquivo: os atalhos $ e $$ do primeiro não chegam aqui.
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const cmp = $('[data-compare]');
  if (cmp) {
    const link = $('[data-cmp-link]', cmp);
    const panels = $$('[data-cmp-panel]', cmp).map((el) => ({ el, stage: $('[data-cmp-stage]', el), img: $('[data-cmp-stage] img', el), s: 1, x: 0, y: 0 }));
    const clamp = (s) => Math.min(8, Math.max(0.25, s));
    const draw = (p) => {
      p.img.style.transform = `translate(${p.x}px, ${p.y}px) scale(${p.s})`;
      const label = $('[data-cmp-zoom-label]', p.el);
      if (label) label.textContent = `${Math.round(p.s * 100)}%`;
    };
    // Com o vínculo ligado, o mesmo zoom/posição vale para os dois painéis.
    const set = (p, s, x, y) => {
      const targets = link && link.checked && !link.disabled ? panels : [p];
      targets.forEach((q) => { q.s = s; q.x = x; q.y = y; draw(q); });
    };
    panels.forEach((p) => {
      $$('[data-cmp-zoom]', p.el).forEach((b) => b.addEventListener('click', () => set(p, clamp(p.s * (b.dataset.cmpZoom === '1' ? 1.25 : 0.8)), p.x, p.y)));
      $('[data-cmp-fit]', p.el)?.addEventListener('click', () => set(p, 1, 0, 0));
      p.stage.addEventListener('wheel', (e) => { e.preventDefault(); set(p, clamp(p.s * (e.deltaY < 0 ? 1.1 : 0.9)), p.x, p.y); }, { passive: false });
      let drag = null;
      p.stage.addEventListener('pointerdown', (e) => { drag = { x: e.clientX - p.x, y: e.clientY - p.y }; p.stage.setPointerCapture(e.pointerId); });
      p.stage.addEventListener('pointermove', (e) => { if (drag) set(p, p.s, e.clientX - drag.x, e.clientY - drag.y); });
      ['pointerup', 'pointercancel'].forEach((t) => p.stage.addEventListener(t, () => { drag = null; }));
      p.stage.addEventListener('keydown', (e) => {
        const step = 40; const k = { ArrowLeft: [step, 0], ArrowRight: [-step, 0], ArrowUp: [0, step], ArrowDown: [0, -step] }[e.key];
        if (k) { e.preventDefault(); set(p, p.s, p.x + k[0], p.y + k[1]); }
        else if (e.key === '+' || e.key === '=') set(p, clamp(p.s * 1.25), p.x, p.y);
        else if (e.key === '-') set(p, clamp(p.s * 0.8), p.x, p.y);
      });
      const marks = $('[data-cmp-marks]', p.el);
      marks?.addEventListener('change', () => { p.img.src = marks.checked ? p.img.dataset.annotated : p.img.dataset.original; });
    });
    // Ao ligar o vínculo, o segundo painel assume o enquadramento do primeiro.
    link?.addEventListener('change', () => { if (link.checked && panels[0]) set(panels[0], panels[0].s, panels[0].x, panels[0].y); });
  }
})();

/* Fases do caso: acompanha o andamento e recarrega quando a consolidação termina. */
(() => {
  'use strict';
  const box = document.querySelector('[data-phase-poll]');
  if (!box) return;
  const url = box.getAttribute('data-phase-poll');
  const tick = () => fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
    .then((r) => (r.ok ? r.json() : null))
    .then((d) => { if (d && !d.busy) { window.location.reload(); } else { setTimeout(tick, 4000); } })
    .catch(() => setTimeout(tick, 8000));
  setTimeout(tick, 3000);
})();
