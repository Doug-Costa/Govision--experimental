// GO Vision Studio — mesa do caso (experimento). Usa o visualizador 3D de superfícies.
import './surface.js';

const root = document.getElementById('gv-studio');
const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
const $ = (s, r = root) => r.querySelector(s);
const $$ = (s, r = root) => Array.from(r.querySelectorAll(s));

if (root) {
  // ---------- abas do painel ----------
  $$('[data-tab]').forEach((b) => b.addEventListener('click', () => {
    $$('[data-tab]').forEach((x) => x.classList.toggle('is-on', x === b));
    $$('[data-pane]').forEach((p) => { p.hidden = p.dataset.pane !== b.dataset.tab; });
  }));

  // ---------- imagem: zoom, arrastar, inverter ----------
  const stage = $('[data-pan]');
  const img = $('[data-pan-img]');
  if (stage && img) {
    let s = 1, x = 0, y = 0, drag = null;
    const apply = () => { img.style.transform = `translate(${x}px, ${y}px) scale(${s})`; };
    const zoom = (f, cx = stage.clientWidth / 2, cy = stage.clientHeight / 2) => {
      const ns = Math.min(8, Math.max(0.5, s * f));
      x = cx - (cx - x) * (ns / s); y = cy - (cy - y) * (ns / s); s = ns; apply();
    };
    stage.addEventListener('wheel', (e) => {
      e.preventDefault();
      const r = stage.getBoundingClientRect();
      zoom(e.deltaY < 0 ? 1.15 : 1 / 1.15, e.clientX - r.left, e.clientY - r.top);
    }, { passive: false });
    stage.addEventListener('pointerdown', (e) => { drag = [e.clientX - x, e.clientY - y]; stage.setPointerCapture(e.pointerId); stage.classList.add('is-drag'); });
    stage.addEventListener('pointermove', (e) => { if (drag) { x = e.clientX - drag[0]; y = e.clientY - drag[1]; apply(); } });
    stage.addEventListener('pointerup', () => { drag = null; stage.classList.remove('is-drag'); });
    stage.addEventListener('dblclick', () => { s = 1; x = 0; y = 0; apply(); });
    $$('[data-zoom]').forEach((b) => b.addEventListener('click', () => {
      if (b.dataset.zoom === 'fit') { s = 1; x = 0; y = 0; apply(); } else zoom(b.dataset.zoom === 'in' ? 1.3 : 1 / 1.3);
    }));
    $('[data-invert]')?.addEventListener('click', () => img.classList.toggle('is-inverted'));
  }

  // ---------- adicionar exame ----------
  const add = $('[data-add]');
  const queue = [];
  const modalities = JSON.parse($('[data-modalities]')?.innerHTML || '{}');
  const VOLUME = /\.(nrrd|nii\.gz|zip)$/i;
  const MODEL = /\.(stl|ply|obj)$/i;
  const guess = (name) => {
    const n = name.toLowerCase();
    if (VOLUME.test(n)) return 'volume';
    if (MODEL.test(n)) return 'model';
    if (n.endsWith('.dcm')) return root.dataset.dicom === '1' ? '' : 'unsupported';
    if (/tele|cefal|ceph|lateral/.test(n)) return 'cephalometric';
    if (/pano|\bpan\b|opg|ortopan/.test(n)) return 'panoramic';
    if (/peri|\bpa\b/.test(n)) return 'periapical';
    if (/extra|perfil|sorriso|face/.test(n)) return 'extraoral_photo';
    if (/intra|foto|img|dsc|photo/.test(n)) return 'intraoral_photo';
    return 'other';
  };
  const today = new Date().toISOString().slice(0, 10);

  function row(item) {
    const tr = document.createElement('tr');
    const name = document.createElement('td');
    name.textContent = item.file.name;
    const type = document.createElement('td');
    if (item.kind === 'volume') type.textContent = root.dataset.slicer === '1' ? 'Tomografia (volume 3D)' : 'Tomografia: executor 3D desligado';
    else if (item.kind === 'model') type.textContent = 'Modelo 3D: em breve';
    else if (item.kind === 'unsupported') type.textContent = 'DICOM desligado neste ambiente';
    else {
      const sel = document.createElement('select');
      sel.className = 'input input-sm';
      if (item.file.name.toLowerCase().endsWith('.dcm')) sel.add(new Option('Automático (pelo DICOM)', ''));
      for (const [k, v] of Object.entries(modalities)) sel.add(new Option(v, k));
      sel.value = item.kind;
      sel.addEventListener('change', () => { item.kind = sel.value; });
      type.append(sel);
    }
    const date = document.createElement('td');
    const d = document.createElement('input');
    d.type = 'date'; d.max = today; d.className = 'input input-sm';
    d.addEventListener('change', () => { item.date = d.value; });
    date.append(d);
    const region = document.createElement('td');
    const r = document.createElement('input');
    r.className = 'input input-sm';
    r.placeholder = item.kind === 'volume' ? 'Nome (ex.: CBCT inicial)' : 'ex.: 36 ou 34-36';
    r.maxLength = 120;
    r.addEventListener('input', () => { item.region = r.value; });
    region.append(r);
    const st = document.createElement('td');
    st.className = 'small';
    item.statusEl = st;
    if (['model', 'unsupported'].includes(item.kind) || (item.kind === 'volume' && root.dataset.slicer !== '1')) {
      item.skip = true;
      st.textContent = 'não será enviado';
    }
    tr.append(name, type, date, region, st);
    return tr;
  }

  function addFiles(files) {
    const body = $('[data-queue] tbody');
    for (const file of files) {
      const item = { file, kind: guess(file.name), date: '', region: '' };
      queue.push(item);
      body.append(row(item));
    }
    $('[data-queue]').hidden = queue.length === 0;
    $('[data-add-foot]').hidden = queue.length === 0;
  }

  const key = () => Array.from(crypto.getRandomValues(new Uint8Array(32)), (b) => (b % 36).toString(36)).join('');

  async function send() {
    const btn = $('[data-send]');
    btn.disabled = true;
    let ok = 0;
    let fail = 0;
    for (const item of queue.filter((i) => !i.skip && !i.done)) {
      item.statusEl.textContent = 'enviando…';
      const fd = new FormData();
      fd.append('_token', csrf);
      let url;
      if (item.kind === 'volume') {
        url = root.dataset.volumeUrl;
        fd.append('volume', item.file);
        fd.append('title', (item.region || item.file.name.replace(/\.(nrrd|nii\.gz|zip)$/i, '')).slice(0, 120));
        fd.append('acquired_on', item.date);
        fd.append('key', key());
      } else {
        url = root.dataset.attachUrl;
        fd.append('batch', key());
        fd.append('files[0]', item.file);
        fd.append('meta[0][modality]', item.kind);
        fd.append('meta[0][acquired_on]', item.date);
        fd.append('meta[0][region]', item.region);
      }
      try {
        const r = await fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } });
        let msg = r.ok ? 'adicionado' : 'não foi aceito';
        if (item.kind !== 'volume') {
          const d = await r.json().catch(() => ({}));
          const res = d.results?.[0];
          msg = res ? (res.ok ? 'adicionado · ' + res.message : res.message) : (d.error || msg);
          if (!res?.ok) throw new Error(msg);
        } else if (!r.ok) {
          throw new Error(msg);
        }
        item.done = true;
        ok++;
        item.statusEl.textContent = msg;
        item.statusEl.className = 'small st-ok';
      } catch (e) {
        fail++;
        item.statusEl.textContent = e.message || 'falhou';
        item.statusEl.className = 'small st-err';
      }
    }
    $('[data-add-msg]').textContent = `${ok} adicionado(s)${fail ? `, ${fail} com problema` : ''}.`;
    btn.disabled = false;
    if (ok && !fail) setTimeout(() => location.reload(), 900);
  }

  if (add) {
    const input = $('[data-file]');
    const clear = () => {
      queue.length = 0;
      $('[data-queue] tbody').replaceChildren();
      $('[data-queue]').hidden = true;
      $('[data-add-foot]').hidden = true;
    };
    $('[data-open-add]')?.addEventListener('click', () => { add.hidden = !add.hidden; });
    $('[data-cancel-add]').addEventListener('click', () => { add.hidden = true; clear(); });
    $('[data-pick]').addEventListener('click', () => input.click());
    input.addEventListener('change', () => { addFiles(input.files); input.value = ''; });
    const drop = $('[data-drop]');
    ['dragenter', 'dragover'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('is-over'); }));
    ['dragleave', 'drop'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.remove('is-over'); }));
    drop.addEventListener('drop', (e) => addFiles(e.dataTransfer.files));
    $('[data-send]').addEventListener('click', send);
    // Arrastar um arquivo para qualquer lugar do Studio abre a área de envio.
    root.addEventListener('dragenter', (e) => { if (e.dataTransfer?.types?.includes('Files')) add.hidden = false; });
  }

  // ---------- faixa de processamento ----------
  const bar = $('[data-activity]');
  if (bar && bar.querySelector('.is-busy')) {
    const tick = async () => {
      try {
        const r = await fetch(root.dataset.statusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const d = await r.json();
        if (!d.activity.length) { location.reload(); return; }
      } catch (e) { /* tenta de novo */ }
      setTimeout(tick, 4000);
    };
    setTimeout(tick, 4000);
  }
}
