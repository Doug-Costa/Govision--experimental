// GO Vision — visualizador do exame (experimento, fase 3).
// Cornerstone3D: janela/nível, deslocamento, zoom e marcações (medida, ângulo, seta, elipse, ponto).
// As marcações são gravadas em coordenadas de pixel da imagem; o servidor calcula as medidas.
import { init as coreInit, RenderingEngine, Enums, utilities, eventTarget } from '@cornerstonejs/core';
import { init as dicomInit } from '@cornerstonejs/dicom-image-loader';
import {
  init as toolsInit, addTool, ToolGroupManager, Enums as ToolEnums, annotation,
  WindowLevelTool, PanTool, ZoomTool, LengthTool, AngleTool, ArrowAnnotateTool, EllipticalROITool, ProbeTool,
} from '@cornerstonejs/tools';

const root = document.getElementById('gv-viewer');
const cfg = root.dataset;
const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
const $ = (s) => root.querySelector(s);

// tipo do GO Vision <-> ferramenta do Cornerstone
const TOOLS = {
  length: LengthTool, angle: AngleTool, arrow: ArrowAnnotateTool, ellipse: EllipticalROITool, point: ProbeTool,
};
const TYPE_OF = Object.fromEntries(Object.entries(TOOLS).map(([t, cls]) => [cls.toolName, t]));
const TYPE_LABEL = { length: 'Medida', angle: 'Ângulo', arrow: 'Seta', ellipse: 'Região', point: 'Ponto' };

const state = { version: 0, dirty: false, meta: new Map(), saved: [] };
const viewportId = 'gv-exam';
const groupId = 'gv-tools';

function status(text, kind = '') {
  const el = $('[data-status]');
  el.textContent = text;
  el.className = 'viewer-status ' + kind;
}

function markDirty() {
  state.dirty = true;
  $('[data-save]').disabled = false;
  status('Alterações não salvas.', 'warn');
  renderList();
}

function annotationsNow() {
  const out = [];
  for (const [type, cls] of Object.entries(TOOLS)) {
    for (const a of annotation.state.getAnnotations(cls.toolName, root.querySelector('[data-viewport]')) || []) {
      out.push({ type, a });
    }
  }
  return out;
}

function toImage(imageId, world) {
  const p = utilities.worldToImageCoords(imageId, world);
  return p ? [Math.round(p[0] * 100) / 100, Math.round(p[1] * 100) / 100] : null;
}

function renderList() {
  const list = $('[data-marks]');
  const items = annotationsNow();
  list.replaceChildren();
  if (!items.length) {
    const li = document.createElement('li');
    li.className = 'muted';
    li.textContent = 'Nenhuma marcação. Escolha uma ferramenta e marque sobre a imagem.';
    list.append(li);
    return;
  }
  const saved = new Map(state.saved.map((m, i) => [i, m]));
  items.forEach(({ type, a }, i) => {
    const uid = a.annotationUID;
    const meta = state.meta.get(uid) || { label: a.data?.label || a.data?.text || '', tooth: '' };
    state.meta.set(uid, meta);
    const li = document.createElement('li');
    li.className = 'mark-row';
    const head = document.createElement('div');
    head.className = 'mark-head';
    const name = document.createElement('strong');
    name.textContent = `${i + 1}. ${TYPE_LABEL[type]}`;
    head.append(name);
    const m = !state.dirty ? saved.get(i)?.measure : null;
    if (m) {
      const v = document.createElement('span');
      v.className = 'mark-measure';
      v.textContent = m.mm != null ? `${m.mm} mm*` : m.deg != null ? `${m.deg}°` : m.px != null ? `${m.px} px` : '';
      head.append(v);
    }
    const label = document.createElement('input');
    label.className = 'input input-sm';
    label.placeholder = 'Rótulo (opcional)';
    label.maxLength = 120;
    label.value = meta.label;
    label.addEventListener('input', () => { meta.label = label.value; markDirty(); });
    const tooth = document.createElement('input');
    tooth.className = 'input input-sm mark-tooth';
    tooth.placeholder = 'Dente';
    tooth.maxLength = 2;
    tooth.inputMode = 'numeric';
    tooth.value = meta.tooth || '';
    tooth.addEventListener('input', () => { meta.tooth = tooth.value.replace(/\D/g, ''); markDirty(); });
    const del = document.createElement('button');
    del.type = 'button';
    del.className = 'btn btn-sm';
    del.textContent = 'Remover';
    del.addEventListener('click', () => {
      annotation.state.removeAnnotation(uid);
      state.meta.delete(uid);
      engine.getViewport(viewportId).render();
      markDirty();
    });
    li.append(head, label, tooth, del);
    list.append(li);
  });
}

function setTool(type) {
  const group = ToolGroupManager.getToolGroup(groupId);
  const primary = [{ mouseButton: ToolEnums.MouseBindings.Primary }];
  for (const cls of [WindowLevelTool, ...Object.values(TOOLS)]) {
    if (group.getToolOptions(cls.toolName)?.mode === ToolEnums.ToolModes.Active) {
      group.setToolPassive(cls.toolName);
    }
  }
  group.setToolActive(type === 'wl' ? WindowLevelTool.toolName : TOOLS[type].toolName, { bindings: primary });
  root.querySelectorAll('[data-tool]').forEach((b) => b.classList.toggle('is-on', b.dataset.tool === type));
}

async function loadMarks(imageId, version) {
  const url = cfg.marksUrl + (version ? '?v=' + version : '');
  const r = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
  if (!r.ok) throw new Error('marks');
  const data = await r.json();
  annotation.state.removeAllAnnotations();
  state.meta.clear();
  for (const m of data.marks) {
    const cls = TOOLS[m.type];
    const world = m.points.map((p) => utilities.imageToWorldCoords(imageId, p));
    if (!cls || world.some((w) => !w)) continue;
    const a = m.type === 'arrow' ? cls.hydrate(viewportId, world, m.label || '') : cls.hydrate(viewportId, world);
    if (a?.annotationUID) state.meta.set(a.annotationUID, { label: m.label || '', tooth: m.tooth || '' });
  }
  state.version = data.version;
  state.saved = data.marks;
  state.dirty = false;
  $('[data-save]').disabled = true;
  $('[data-version]').textContent = data.version ? `Versão ${data.version}${data.author ? ' · ' + data.author : ''}` : 'Sem marcações salvas';
  status(data.version ? 'Marcações carregadas.' : 'Pronto.', 'ok');
  engine.getViewport(viewportId).render();
  renderList();
}

async function save(imageId) {
  const marks = [];
  for (const { type, a } of annotationsNow()) {
    const pts = (a.data?.handles?.points || []).map((w) => toImage(imageId, w));
    if (pts.some((p) => !p)) continue;
    const meta = state.meta.get(a.annotationUID) || {};
    marks.push({ type, points: pts, label: (type === 'arrow' ? (meta.label || a.data?.text || '') : meta.label) || '', tooth: meta.tooth || '' });
  }
  $('[data-save]').disabled = true;
  status('Salvando…');
  const r = await fetch(cfg.marksUrl, {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
    body: JSON.stringify({ expected_version: state.version, marks }),
  });
  const data = await r.json().catch(() => ({}));
  if (!r.ok) {
    status(data.error || 'Não foi possível salvar. Tente novamente.', 'err');
    $('[data-save]').disabled = false;
    return;
  }
  state.version = data.version;
  state.saved = data.marks;
  state.dirty = false;
  $('[data-version]').textContent = `Versão ${data.version} salva`;
  status('Marcações salvas como versão ' + data.version + '.', 'ok');
  renderList();
}

let engine;

async function main() {
  await coreInit();
  dicomInit({ maxWebWorkers: 2 });
  toolsInit();
  [WindowLevelTool, PanTool, ZoomTool, ...Object.values(TOOLS)].forEach((t) => addTool(t));

  const element = $('[data-viewport]');
  element.oncontextmenu = (e) => e.preventDefault();
  engine = new RenderingEngine('gv-engine');
  engine.enableElement({ viewportId, type: Enums.ViewportType.STACK, element });
  const group = ToolGroupManager.createToolGroup(groupId);
  [WindowLevelTool, PanTool, ZoomTool, ...Object.values(TOOLS)].forEach((t) => group.addTool(t.toolName));
  group.setToolConfiguration(ArrowAnnotateTool.toolName, {
    getTextCallback: (done) => done(window.prompt('Texto da seta (opcional):') || ''),
    changeTextCallback: (data, evt, done) => done(window.prompt('Texto da seta:', data.data?.text || '') ?? data.data?.text),
  });
  group.addViewport(viewportId, 'gv-engine');
  group.setToolActive(PanTool.toolName, { bindings: [{ mouseButton: ToolEnums.MouseBindings.Auxiliary }] });
  group.setToolActive(ZoomTool.toolName, { bindings: [{ mouseButton: ToolEnums.MouseBindings.Secondary }] });
  setTool('wl');

  const imageId = 'wadouri:' + new URL(cfg.dicomUrl, location.href).href;
  const viewport = engine.getViewport(viewportId);
  status('Carregando o DICOM…');
  await viewport.setStack([imageId]);
  viewport.render();

  root.querySelectorAll('[data-tool]').forEach((b) => b.addEventListener('click', () => setTool(b.dataset.tool)));
  $('[data-reset]').addEventListener('click', () => { viewport.resetCamera(); viewport.resetProperties(); viewport.render(); });
  $('[data-invert]').addEventListener('click', () => { viewport.setProperties({ invert: !viewport.getProperties().invert }); viewport.render(); });
  $('[data-save]').addEventListener('click', () => save(imageId));
  $('[data-versions]')?.addEventListener('change', (e) => {
    if (state.dirty && !window.confirm('Descartar alterações não salvas?')) return;
    loadMarks(imageId, e.target.value ? Number(e.target.value) : 0).catch(() => status('Não foi possível abrir esta versão.', 'err'));
  });
  for (const ev of [ToolEnums.Events.ANNOTATION_COMPLETED, ToolEnums.Events.ANNOTATION_MODIFIED, ToolEnums.Events.ANNOTATION_REMOVED]) {
    eventTarget.addEventListener(ev, markDirty);
  }
  window.addEventListener('beforeunload', (e) => { if (state.dirty) e.preventDefault(); });

  await loadMarks(imageId, 0);
}

main().catch((e) => {
  console.error(e);
  status('Não foi possível abrir o visualizador neste navegador.', 'err');
});
