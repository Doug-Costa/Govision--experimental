// GO Vision — superfícies 3D geradas no Slicer (experimento, fase 4). vtk.js, mesma origem.
import '@kitware/vtk.js/Rendering/Profiles/Geometry';
import vtkGenericRenderWindow from '@kitware/vtk.js/Rendering/Misc/GenericRenderWindow';
import vtkSTLReader from '@kitware/vtk.js/IO/Geometry/STLReader';
import vtkMapper from '@kitware/vtk.js/Rendering/Core/Mapper';
import vtkActor from '@kitware/vtk.js/Rendering/Core/Actor';

const root = document.getElementById('gv-surfaces');
if (root) {
  const view = root.querySelector('[data-view3d]');
  const status = root.querySelector('[data-status3d]');
  const grw = vtkGenericRenderWindow.newInstance({ background: [0.07, 0.09, 0.13] });
  grw.setContainer(view);
  grw.resize();
  window.addEventListener('resize', () => grw.resize());
  const renderer = grw.getRenderer();
  const rw = grw.getRenderWindow();
  const actors = new Map();
  const palette = [[0.93, 0.89, 0.80], [0.85, 0.55, 0.60], [0.55, 0.75, 0.90], [0.65, 0.85, 0.60]];

  function camera(dir) {
    const cam = renderer.getActiveCamera();
    renderer.resetCamera();
    const fp = cam.getFocalPoint();
    const d = cam.getDistance();
    // LPS: frente = -Y (anterior), superior = +Z
    const pos = { front: [0, -1, 0], top: [0, 0, 1], side: [1, 0, 0] }[dir] || [0, -1, 0];
    cam.setPosition(fp[0] + pos[0] * d, fp[1] + pos[1] * d, fp[2] + pos[2] * d);
    cam.setViewUp(...(dir === 'top' ? [0, -1, 0] : [0, 0, 1]));
    renderer.resetCamera();
    rw.render();
  }

  async function load(input, i) {
    const url = input.dataset.url;
    if (actors.has(url)) {
      actors.get(url).setVisibility(input.checked);
      rw.render();
      return;
    }
    if (!input.checked) return;
    status.textContent = 'Carregando superfície…';
    const r = await fetch(url, { credentials: 'same-origin' });
    if (!r.ok) { status.textContent = 'Não foi possível abrir a superfície.'; return; }
    const reader = vtkSTLReader.newInstance();
    reader.parseAsArrayBuffer(await r.arrayBuffer());
    const mapper = vtkMapper.newInstance();
    mapper.setInputConnection(reader.getOutputPort());
    mapper.setScalarVisibility(false);
    const actor = vtkActor.newInstance();
    actor.setMapper(mapper);
    actor.getProperty().setColor(...palette[i % palette.length]);
    actor.getProperty().setSpecular(0.25);
    actors.set(url, actor);
    renderer.addActor(actor);
    if (actors.size === 1) camera('front'); else rw.render();
    status.textContent = 'Arraste para girar · roda: zoom · Shift + arrastar: mover.';
  }

  const inputs = [...root.querySelectorAll('[data-surface]')];
  inputs.forEach((inp, i) => inp.addEventListener('change', () => load(inp, i)));
  document.querySelectorAll('[data-cam]').forEach((b) => b.addEventListener('click', () => camera(b.dataset.cam)));
  root.querySelector('[data-opacity]')?.addEventListener('input', (e) => {
    actors.forEach((a) => a.getProperty().setOpacity(Number(e.target.value) / 100));
    rw.render();
  });
  if (inputs[0]) { inputs[0].checked = true; load(inputs[0], 0); }
  else status.textContent = 'Nenhuma superfície gerada ainda.';
}

// Atualiza a página quando uma tarefa do Slicer termina.
const poll = document.querySelector('[data-slicer-poll]');
if (poll) {
  const tick = async () => {
    try {
      const r = await fetch(poll.dataset.slicerPoll, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      const d = await r.json();
      if (!d.busy) { location.reload(); return; }
    } catch (e) { /* tenta de novo */ }
    setTimeout(tick, 3000);
  };
  setTimeout(tick, 3000);
}
