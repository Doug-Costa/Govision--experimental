# Utilitários dos roteiros do GO Vision dentro do Slicer. Nunca grava identificação do paciente.
import argparse
import json
import os
import sys
import traceback

import slicer


def args():
    p = argparse.ArgumentParser()
    p.add_argument('--input', required=True)
    p.add_argument('--out', required=True)
    p.add_argument('--params', default='{}')
    a, _ = p.parse_known_args(sys.argv[1:])
    return a.input, a.out, json.loads(a.params)


def finish(out, result):
    with open(os.path.join(out, 'result.json'), 'w') as fh:
        json.dump(result, fh)
    slicer.util.exit(0 if result.get('ok') else 1)


def run(main):
    inp, out, params = args()
    try:
        finish(out, {'ok': True, **main(inp, out, params), 'slicer': slicer.app.applicationVersion})
    except Exception as e:  # noqa: BLE001
        traceback.print_exc()
        finish(out, {'ok': False, 'error': f'{type(e).__name__}: {e}'[:300]})


def load_volume(path):
    if os.path.isdir(path):
        from DICOMLib import DICOMUtils
        with DICOMUtils.TemporaryDICOMDatabase() as db:
            DICOMUtils.importDicom(path, db)
            patients = db.patients()
            if len(patients) != 1:
                raise ValueError('a série deve conter um único paciente')
            loaded = DICOMUtils.loadPatientByUID(patients[0])
        vols = [slicer.mrmlScene.GetNodeByID(i) for i in loaded]
        vols = [v for v in vols if v and v.IsA('vtkMRMLScalarVolumeNode')]
        if not vols:
            raise ValueError('nenhum volume na série DICOM')
        # A maior série carregada é o volume.
        return max(vols, key=lambda v: v.GetImageData().GetNumberOfPoints())
    node = slicer.util.loadVolume(path)
    if not node:
        raise ValueError('volume não pôde ser lido')
    return node


def geometry(node):
    import numpy as np
    img = node.GetImageData()
    arr = slicer.util.arrayFromVolume(node)
    m = __import__('vtk').vtkMatrix4x4()
    node.GetIJKToRASMatrix(m)
    return {
        'dimensions': list(img.GetDimensions()),
        'spacing_mm': [round(s, 4) for s in node.GetSpacing()],
        'origin_ras': [round(o, 3) for o in node.GetOrigin()],
        'ijk_to_ras': [[round(m.GetElement(r, c), 6) for c in range(4)] for r in range(4)],
        'scalar_type': img.GetScalarTypeAsString(),
        'range': [float(arr.min()), float(arr.max())],
        'percentiles': {str(q): float(np.percentile(arr, q)) for q in (1, 50, 99)},
        'voxels': int(arr.size),
    }
