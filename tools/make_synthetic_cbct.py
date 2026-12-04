"""Volume sintético estilo CBCT (NRRD, int16) para testar o executor do Slicer.
Arcada estilizada: osso em U, 14 'dentes' cilíndricos com coroa mais densa. Nenhum paciente real."""
import gzip
import math
import sys

import numpy as np

out = sys.argv[1] if len(sys.argv) > 1 else 'sintetica-cbct.nrrd'
nx, ny, nz, sp = 160, 160, 96, 0.5  # 80 x 80 x 48 mm
z, y, x = np.mgrid[0:nz, 0:ny, 0:nx].astype(np.float32)
vol = np.full((nz, ny, nx), -1000, np.int16)
rng = np.random.default_rng(7)
cx, cy, R = nx / 2, ny * 0.30, 52.0
# osso basal: tubo em U (semicírculo) entre z 10 e 50
r = np.hypot(x - cx, y - cy)
ang = np.arctan2(y - cy, x - cx)
bone = (np.abs(r - R) < 9) & (ang > 0.05) & (ang < math.pi - 0.05) & (z > 10) & (z < 50)
vol[bone] = 700
for i in range(14):
    a = 0.18 + i * (math.pi - 0.36) / 13
    tx, ty = cx + R * math.cos(a), cy + R * math.sin(a)
    rad = 4.2 if i in (0, 1, 12, 13) else 3.2
    d = np.hypot(x - tx, y - ty)
    vol[(d < rad * 0.6) & (z > 18) & (z <= 54)] = 1500   # raiz
    vol[(d < rad) & (z > 54) & (z < 72)] = 2600          # coroa (esmalte)
vol = (vol + rng.normal(0, 25, vol.shape)).astype(np.int16)
header = (
    "NRRD0004\n# Volume sintético GO Vision: sem paciente real\ntype: int16\ndimension: 3\n"
    "space: left-posterior-superior\nsizes: %d %d %d\nspace directions: (%g,0,0) (0,%g,0) (0,0,%g)\n"
    "kinds: domain domain domain\nendian: little\nencoding: gzip\nspace origin: (0,0,0)\n\n" % (nx, ny, nz, sp, sp, sp)
)
with open(out, 'wb') as fh:
    fh.write(header.encode())
    fh.write(gzip.compress(vol.tobytes(order='C'), 6))
print(out, vol.shape, vol.min(), vol.max())
