"""GO Vision — executor do 3D Slicer (experimento local, fase 4).

API mínima e fechada:
  GET  /health                       versão do Slicer e fila
  POST /jobs   (multipart)           kind + file + params (JSON); só tarefas da lista KINDS
  GET  /jobs/{id}                    estado, resultado e arquivos gerados
  GET  /jobs/{id}/files/{name}       arquivo gerado (nomes conferidos)
Autenticação: Bearer com o token do arquivo SLICER_TOKEN_FILE. Uma tarefa por vez.
"""
import hmac
import json
import os
import re
import shutil
import subprocess
import threading
import time
import uuid
import zipfile
from pathlib import Path

from fastapi import FastAPI, File, Form, Header, HTTPException, UploadFile
from fastapi.responses import FileResponse

WORK = Path(os.environ.get('SLICER_WORK', '/work'))
SLICER = os.environ.get('SLICER_BIN', '/opt/slicer/Slicer')
TOKEN_FILE = os.environ.get('SLICER_TOKEN_FILE', '/run/secrets/slicer_token')
MAX_INPUT = int(os.environ.get('SLICER_MAX_INPUT_BYTES', str(400 * 1024 * 1024)))
JOBS_DIR = Path(__file__).parent / 'jobs'

# Lista fechada: tarefa -> (roteiro, tempo máximo em s, extensões aceitas, validador de parâmetros)
def _num(p, k, lo, hi, default):
    v = p.get(k, default)
    if not isinstance(v, (int, float)) or isinstance(v, bool) or not (lo <= v <= hi):
        raise HTTPException(422, f'parâmetro inválido: {k}')
    return float(v)


def _surface_params(p):
    lower = _num(p, 'lower', -5000, 60000, 1200)
    upper = _num(p, 'upper', -5000, 60000, 60000)
    if lower >= upper:
        raise HTTPException(422, 'lower deve ser menor que upper')
    return {'lower': lower, 'upper': upper, 'smoothing': _num(p, 'smoothing', 0, 1, 0.5),
            'decimate': _num(p, 'decimate', 0, 0.95, 0.5), 'largest_only': bool(p.get('largest_only', False))}


KINDS = {
    'volume_info': ('volume_info.py', 300, ('.nrrd', '.nii', '.nii.gz', '.zip'), lambda p: {}),
    'threshold_surface': ('threshold_surface.py', 900, ('.nrrd', '.nii', '.nii.gz', '.zip'), _surface_params),
}

FILE_NAME = re.compile(r'^[a-z0-9][a-z0-9_.-]{0,80}\.(json|stl|vtp|nrrd|png|txt)$')
ID = re.compile(r'^[0-9a-f]{32}$')

app = FastAPI(title='govision-slicer', docs_url=None, redoc_url=None, openapi_url=None)
_lock = threading.Lock()
_queue = []


def _token():
    try:
        return Path(TOKEN_FILE).read_text().strip()
    except OSError:
        return ''


def _auth(authorization):
    expected = _token()
    given = (authorization or '').removeprefix('Bearer ').strip()
    if not expected or not hmac.compare_digest(given, expected):
        raise HTTPException(401, 'não autorizado')


def _state(job_dir, **kw):
    f = job_dir / 'state.json'
    s = json.loads(f.read_text()) if f.exists() else {}
    s.update(kw)
    tmp = job_dir / 'state.tmp'
    tmp.write_text(json.dumps(s))
    tmp.replace(f)
    return s


def _suffix(name):
    n = name.lower()
    for ext in ('.nii.gz', '.nrrd', '.nii', '.zip'):
        if n.endswith(ext):
            return ext
    return ''


def _run(job_id):
    job_dir = WORK / job_id
    s = json.loads((job_dir / 'state.json').read_text())
    script, timeout, _, _ = KINDS[s['kind']]
    with _lock:
        _queue.remove(job_id)
        _state(job_dir, status='running', started_at=time.time())
        out = job_dir / 'out'
        out.mkdir(exist_ok=True)
        cmd = ['xvfb-run', '-a', SLICER, '--no-splash', '--no-main-window', '--disable-settings',
               '--python-script', str(JOBS_DIR / script),
               '--input', s['input'], '--out', str(out), '--params', json.dumps(s['params'])]
        log = job_dir / 'slicer.log'
        try:
            with open(log, 'wb') as fh:
                proc = subprocess.run(cmd, stdout=fh, stderr=subprocess.STDOUT, timeout=timeout, cwd=str(job_dir))
            result_file = out / 'result.json'
            if result_file.exists():
                result = json.loads(result_file.read_text())
                ok = result.get('ok') is True
                _state(job_dir, status='succeeded' if ok else 'failed', result=result,
                       error=None if ok else str(result.get('error', 'falha'))[:300], exit_code=proc.returncode)
            else:
                _state(job_dir, status='failed', error='o Slicer terminou sem resultado', exit_code=proc.returncode)
        except subprocess.TimeoutExpired:
            _state(job_dir, status='failed', error='tempo máximo excedido')
        finally:
            _state(job_dir, finished_at=time.time())
            shutil.rmtree(job_dir / 'tmp', ignore_errors=True)


@app.get('/health')
def health(authorization: str | None = Header(None)):
    _auth(authorization)
    version = ''
    try:
        version = subprocess.run(['xvfb-run', '-a', SLICER, '--version'], capture_output=True, text=True, timeout=60).stdout.strip()
    except Exception:  # noqa: BLE001
        pass
    return {'ok': True, 'slicer': version, 'kinds': sorted(KINDS), 'queued': len(_queue), 'busy': _lock.locked()}


@app.post('/jobs', status_code=202)
async def create(kind: str = Form(...), params: str = Form('{}'), file: UploadFile = File(...),
                 authorization: str | None = Header(None)):
    _auth(authorization)
    if kind not in KINDS:
        raise HTTPException(422, 'tarefa não permitida')
    try:
        p = json.loads(params)
        assert isinstance(p, dict)
    except Exception:  # noqa: BLE001
        raise HTTPException(422, 'params inválido')
    _, _, exts, validate = KINDS[kind]
    clean = validate(p)
    ext = _suffix(file.filename or '')
    if ext not in exts:
        raise HTTPException(422, 'formato de entrada não aceito')
    job_id = uuid.uuid4().hex
    job_dir = WORK / job_id
    (job_dir / 'in').mkdir(parents=True)
    target = job_dir / 'in' / ('input' + ext)
    size = 0
    with open(target, 'wb') as fh:
        while chunk := await file.read(1 << 20):
            size += len(chunk)
            if size > MAX_INPUT:
                fh.close()
                shutil.rmtree(job_dir, ignore_errors=True)
                raise HTTPException(413, 'arquivo grande demais')
            fh.write(chunk)
    input_path = str(target)
    if ext == '.zip':
        # Série DICOM compactada: extração com nomes conferidos (sem caminhos absolutos ou "..").
        dest = job_dir / 'tmp' / 'dicom'
        dest.mkdir(parents=True)
        try:
            with zipfile.ZipFile(target) as z:
                infos = [i for i in z.infolist() if not i.is_dir()]
                if not infos or len(infos) > 4000 or sum(i.file_size for i in infos) > 2 * MAX_INPUT:
                    raise ValueError('zip')
                for n, i in enumerate(infos):
                    with z.open(i) as src, open(dest / f'{n:05d}.dcm', 'wb') as dst:
                        shutil.copyfileobj(src, dst)
        except Exception:  # noqa: BLE001
            shutil.rmtree(job_dir, ignore_errors=True)
            raise HTTPException(422, 'zip DICOM inválido')
        input_path = str(dest)
    _state(job_dir, id=job_id, kind=kind, params=clean, input=input_path, input_bytes=size,
           status='queued', created_at=time.time())
    _queue.append(job_id)
    threading.Thread(target=_run, args=(job_id,), daemon=True).start()
    return {'id': job_id, 'status': 'queued'}


@app.get('/jobs/{job_id}')
def show(job_id: str, authorization: str | None = Header(None)):
    _auth(authorization)
    if not ID.match(job_id) or not (WORK / job_id / 'state.json').exists():
        raise HTTPException(404, 'não encontrado')
    s = json.loads((WORK / job_id / 'state.json').read_text())
    out = WORK / job_id / 'out'
    files = sorted(f.name for f in out.iterdir() if f.is_file() and FILE_NAME.match(f.name)) if out.exists() else []
    s.pop('input', None)
    return {**s, 'files': files}


@app.get('/jobs/{job_id}/files/{name}')
def download(job_id: str, name: str, authorization: str | None = Header(None)):
    _auth(authorization)
    if not ID.match(job_id) or not FILE_NAME.match(name):
        raise HTTPException(404, 'não encontrado')
    f = WORK / job_id / 'out' / name
    if not f.is_file():
        raise HTTPException(404, 'não encontrado')
    return FileResponse(f)
