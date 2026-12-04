import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common
import vtk


def preview(node, out):
    # Projeção de intensidade máxima axial, janela pelos percentis 1-99.9: só para reconhecer o volume.
    import numpy as np
    import slicer
    arr = slicer.util.arrayFromVolume(node).astype(np.float32)
    mip = arr.max(axis=0)
    lo, hi = np.percentile(mip, 1), np.percentile(mip, 99.9)
    img8 = np.clip((mip - lo) / max(hi - lo, 1e-6) * 255, 0, 255).astype(np.uint8)
    img8 = np.ascontiguousarray(img8[::-1, :])  # linha 0 no topo da imagem PNG
    h, w = img8.shape
    data = vtk.vtkImageData()
    data.SetDimensions(w, h, 1)
    data.AllocateScalars(vtk.VTK_UNSIGNED_CHAR, 1)
    from vtk.util import numpy_support
    data.GetPointData().SetScalars(numpy_support.numpy_to_vtk(img8.ravel(), deep=True, array_type=vtk.VTK_UNSIGNED_CHAR))
    wr = vtk.vtkPNGWriter()
    wr.SetFileName(os.path.join(out, 'preview.png'))
    wr.SetInputData(data)
    wr.Write()
    return {'file': 'preview.png', 'width': w, 'height': h, 'kind': 'axial_mip'}


def main(inp, out, params):
    node = common.load_volume(inp)
    return {'kind': 'volume_info', 'geometry': common.geometry(node), 'preview': preview(node, out)}


common.run(main)
