// GO Vision — cefalometria lateral (experimento). Marcação guiada, linhas e ângulos ao vivo.
// Os mesmos cálculos rodam no servidor ao salvar; o valor gravado é o do servidor.
const root = document.getElementById('gv-ceph');
const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';

if (root) {
  const $ = (s) => root.querySelector(s);
  const $$ = (s) => Array.from(root.querySelectorAll(s));
  const NS = 'http://www.w3.org/2000/svg';
  const LM = JSON.parse($('[data-landmarks]').innerHTML);
  const ORDER = Object.keys(LM);
  const canvas = $('[data-canvas]');
  const layer = $('[data-layer]');
  const img = $('[data-img]');
  const svg = $('[data-svg]');
  const state = { points: {}, version: 0, current: ORDER[0], dirty: false, spacing: null, w: 0, h: 0, history: [], lines: true };
  let view = { s: 1, x: 0, y: 0 };

  const MEAN = {
    SNA: [82, 2], SNB: [80, 2], ANB: [2, 2], SN_GoMe: [32, 5], FMA: [25, 5], IMPA: [90, 5], U1_SN: [103, 6], INTERINC: [131, 6], PP_SN: [8, 3],
  };
  const LINES = [['S', 'N'], ['Po', 'Or'], ['Go', 'Me'], ['N', 'A'], ['N', 'B'], ['U1a', 'U1t'], ['L1a', 'L1t'], ['ANS', 'PNS']];

  function status(t, cls = '') { const el = $('[data-status]'); el.textContent = t; el.className = 'st-caption ' + cls; }

  function applyView() { layer.style.transform = `translate(${view.x}px, ${view.y}px) scale(${view.s})`; }
  function fit() {
    const s = Math.min(canvas.clientWidth / state.w, canvas.clientHeight / state.h) * 0.96;
    view = { s, x: (canvas.clientWidth - state.w * s) / 2, y: (canvas.clientHeight - state.h * s) / 2 };
    applyView();
  }
  function zoom(f, cx = canvas.clientWidth / 2, cy = canvas.clientHeight / 2) {
    const ns = Math.min(12, Math.max(0.1, view.s * f));
    view.x = cx - (cx - view.x) * (ns / view.s); view.y = cy - (cy - view.y) * (ns / view.s); view.s = ns; applyView();
    draw();
  }
  function toImage(e) {
    const r = canvas.getBoundingClientRect();
    return [Math.round(((e.clientX - r.left - view.x) / view.s) * 10) / 10, Math.round(((e.clientY - r.top - view.y) / view.s) * 10) / 10];
  }

  // ---------- geometria (igual ao servidor) ----------
  const P = (k) => [state.points[k][0] * (state.spacing?.[1] ?? 1), state.points[k][1] * (state.spacing?.[0] ?? 1)];
  const V = (a, b) => { const p = P(a), q = P(b); return [q[0] - p[0], q[1] - p[1]]; };
  const ANG = (u, v) => { const n = Math.hypot(...u) * Math.hypot(...v); return n ? (Math.acos(Math.max(-1, Math.min(1, (u[0] * v[0] + u[1] * v[1]) / n))) * 180) / Math.PI : null; };
  const LN = (u, v) => { const a = ANG(u, v); return a === null ? null : Math.min(a, 180 - a); };
  const CALC = {
    SNA: [['S', 'N', 'A'], () => ANG(V('N', 'S'), V('N', 'A'))],
    SNB: [['S', 'N', 'B'], () => ANG(V('N', 'S'), V('N', 'B'))],
    ANB: [['S', 'N', 'A', 'B'], () => ANG(V('N', 'S'), V('N', 'A')) - ANG(V('N', 'S'), V('N', 'B'))],
    SN_GoMe: [['S', 'N', 'Go', 'Me'], () => LN(V('S', 'N'), V('Go', 'Me'))],
    FMA: [['Po', 'Or', 'Go', 'Me'], () => LN(V('Po', 'Or'), V('Go', 'Me'))],
    IMPA: [['L1a', 'L1t', 'Go', 'Me'], () => ANG(V('L1a', 'L1t'), V('Me', 'Go'))],
    U1_SN: [['U1a', 'U1t', 'S', 'N'], () => ANG(V('U1a', 'U1t'), V('N', 'S'))],
    INTERINC: [['U1a', 'U1t', 'L1a', 'L1t'], () => ANG(V('U1t', 'U1a'), V('L1t', 'L1a'))],
    PP_SN: [['S', 'N', 'ANS', 'PNS'], () => LN(V('S', 'N'), V('PNS', 'ANS'))],
  };

  function measures(server) {
    for (const [k, [needs, fn]] of Object.entries(CALC)) {
      const row = root.querySelector(`[data-measure="${k}"]`);
      const read = root.querySelector(`[data-read="${k}"]`);
      const cell = row.querySelector('[data-val]');
      const srv = server?.[k];
      const v = srv ? srv.value : (needs.every((n) => state.points[n]) ? fn() : null);
      row.classList.remove('is-low', 'is-high', 'is-ok');
      if (v === null || v === undefined || Number.isNaN(v)) { cell.textContent = '—'; read.hidden = true; continue; }
      const z = (v - MEAN[k][0]) / MEAN[k][1];
      cell.textContent = `${Math.round(v * 10) / 10}°`;
      row.classList.add(z < -1 ? 'is-low' : z > 1 ? 'is-high' : 'is-ok');
      read.hidden = !srv || srv.flag === 'normal';
      if (srv) read.firstElementChild.textContent = srv.reading;
    }
  }

  // ---------- desenho ----------
  function el(name, attrs) { const n = document.createElementNS(NS, name); for (const [k, v] of Object.entries(attrs)) n.setAttribute(k, v); return n; }
  function draw() {
    svg.replaceChildren();
    const r = 5 / view.s;
    const sw = 1.6 / view.s;
    if (state.lines) {
      for (const [a, b] of LINES) {
        if (!state.points[a] || !state.points[b]) continue;
        const [x1, y1] = state.points[a];
        const [x2, y2] = state.points[b];
        // Retas de referência estendidas além dos pontos para facilitar a leitura.
        const dx = x2 - x1, dy = y2 - y1, ext = 0.25;
        svg.append(el('line', { x1: x1 - dx * ext, y1: y1 - dy * ext, x2: x2 + dx * ext, y2: y2 + dy * ext, class: 'ceph-line', 'stroke-width': sw }));
      }
    }
    for (const [k, [x, y]] of Object.entries(state.points)) {
      const g = el('g', { class: 'ceph-pt' + (k === state.current ? ' is-current' : ''), 'data-pt': k });
      g.append(el('circle', { cx: x, cy: y, r: r * 1.8, class: 'ceph-hit' }));
      g.append(el('circle', { cx: x, cy: y, r, 'stroke-width': sw }));
      const t = el('text', { x: x + r * 1.6, y: y - r * 1.2, 'font-size': 13 / view.s });
      t.textContent = LM[k].abbr;
      g.append(t);
      svg.append(g);
    }
    $$('[data-step]').forEach((b) => {
      b.classList.toggle('is-done', !!state.points[b.dataset.step]);
      b.classList.toggle('is-current', b.dataset.step === state.current);
    });
    $('[data-count]').textContent = Object.keys(state.points).length;
    const cur = LM[state.current];
    $('[data-prompt]').innerHTML = '';
    if (cur) {
      $('[data-prompt]').append('Clique para marcar ', Object.assign(document.createElement('strong'), { textContent: `${cur.abbr} — ${cur.name}` }), '.');
    } else {
      $('[data-prompt]').textContent = 'Todos os pontos marcados. Confira e salve.';
    }
    measures(state.dirty ? null : state.server);
  }
  function nextMissing(from) {
    const i = ORDER.indexOf(from);
    return [...ORDER.slice(i + 1), ...ORDER.slice(0, i + 1)].find((k) => !state.points[k]) || null;
  }
  function changed() { state.dirty = true; $('[data-save]').disabled = false; status('Alterações não salvas.', 'st-warn'); draw(); }

  // ---------- interação ----------
  let drag = null;
  let pending = null;
  let pan = null;
  let space = false;
  window.addEventListener('keydown', (e) => { if (e.code === 'Space' && e.target === document.body) { space = true; e.preventDefault(); } });
  window.addEventListener('keyup', (e) => { if (e.code === 'Space') space = false; });
  canvas.addEventListener('wheel', (e) => { e.preventDefault(); const r = canvas.getBoundingClientRect(); zoom(e.deltaY < 0 ? 1.15 : 1 / 1.15, e.clientX - r.left, e.clientY - r.top); }, { passive: false });
  canvas.addEventListener('pointerdown', (e) => {
    const hit = e.target.closest?.('[data-pt]');
    if (space || e.button === 1) { pan = [e.clientX - view.x, e.clientY - view.y]; canvas.setPointerCapture(e.pointerId); return; }
    if (e.button !== 0) return;
    // Sobre um ponto existente: arrastar move o ponto; clique simples marca o ponto atual
    // (pontos vizinhos, como A e ápice do incisivo, ficam muito próximos).
    if (hit) { pending = { pt: hit.dataset.pt, x: e.clientX, y: e.clientY, at: toImage(e) }; canvas.setPointerCapture(e.pointerId); return; }
    place(toImage(e));
  });
  function place(p) {
    if (!state.current) return;
    if (p[0] < 0 || p[1] < 0 || p[0] > state.w || p[1] > state.h) return;
    state.history.push([state.current, state.points[state.current]]);
    state.points[state.current] = p;
    state.current = nextMissing(state.current);
    changed();
  }
  canvas.addEventListener('pointermove', (e) => {
    if (pan) { view.x = e.clientX - pan[0]; view.y = e.clientY - pan[1]; applyView(); return; }
    if (pending && Math.hypot(e.clientX - pending.x, e.clientY - pending.y) > 4) {
      drag = pending.pt; state.current = drag; pending = null;
      state.history.push([drag, state.points[drag]]);
    }
    if (drag) {
      const p = toImage(e);
      state.points[drag] = [Math.min(state.w, Math.max(0, p[0])), Math.min(state.h, Math.max(0, p[1]))];
      state.dirty = true;
      draw();
    }
  });
  canvas.addEventListener('pointerup', () => {
    if (pending) {
      const { pt, at } = pending;
      pending = null;
      if (state.current && !state.points[state.current] && pt !== state.current) place(at);
      else { state.current = pt; draw(); }
    }
    if (drag) changed();
    drag = null; pan = null;
  });
  $$('[data-step]').forEach((b) => b.addEventListener('click', () => { state.current = b.dataset.step; draw(); }));
  $$('[data-zoom]').forEach((b) => b.addEventListener('click', () => (b.dataset.zoom === 'fit' ? (fit(), draw()) : zoom(b.dataset.zoom === 'in' ? 1.3 : 1 / 1.3))));
  $('[data-invert]').addEventListener('click', () => img.classList.toggle('is-inverted'));
  $('[data-lines]').addEventListener('click', () => { state.lines = !state.lines; draw(); });
  $('[data-undo]').addEventListener('click', () => {
    const last = state.history.pop();
    if (!last) return;
    const [k, prev] = last;
    if (prev) state.points[k] = prev; else delete state.points[k];
    state.current = k;
    changed();
  });

  async function load(version) {
    const r = await fetch(root.dataset.url + (version ? '?v=' + version : ''), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const d = await r.json();
    state.points = d.points || {};
    state.version = d.version;
    state.server = d.measures;
    state.spacing = d.spacing;
    state.w = d.image.width;
    state.h = d.image.height;
    state.dirty = false;
    state.history = [];
    state.current = ORDER.find((k) => !state.points[k]) || null;
    $('[data-save]').disabled = true;
    $('[data-version]').textContent = d.version ? `Traçado versão ${d.version}${d.author ? ' · ' + d.author : ''}` : 'Sem traçado salvo';
    if (!img.src) {
      img.src = d.image.url;
      await img.decode().catch(() => {});
      svg.setAttribute('viewBox', `0 0 ${state.w} ${state.h}`);
      svg.setAttribute('width', state.w);
      svg.setAttribute('height', state.h);
      fit();
    }
    status(d.version ? 'Traçado carregado.' : 'Marque os pontos na ordem sugerida; você pode pular e voltar.', 'st-ok');
    draw();
  }

  $('[data-save]').addEventListener('click', async () => {
    $('[data-save]').disabled = true;
    status('Salvando…');
    const r = await fetch(root.dataset.url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
      body: JSON.stringify({ expected_version: state.version, points: state.points }),
    });
    const d = await r.json().catch(() => ({}));
    if (!r.ok) { status(d.error || 'Não foi possível salvar.', 'st-err'); $('[data-save]').disabled = false; return; }
    state.version = d.version;
    state.server = d.measures;
    state.dirty = false;
    $('[data-version]').textContent = `Traçado versão ${d.version} salvo`;
    status(`Traçado salvo como versão ${d.version}. As medidas entram na próxima fase do caso.`, 'st-ok');
    draw();
  });
  $('[data-versions]')?.addEventListener('change', (e) => {
    if (state.dirty && !window.confirm('Descartar alterações não salvas?')) return;
    load(e.target.value ? Number(e.target.value) : 0);
  });
  window.addEventListener('beforeunload', (e) => { if (state.dirty) e.preventDefault(); });
  window.addEventListener('resize', () => { fit(); draw(); });
  load(0).catch(() => status('Não foi possível abrir o traçado.', 'st-err'));
}
