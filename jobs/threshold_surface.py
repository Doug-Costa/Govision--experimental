# Volume -> segmentação por limiar -> superfície fechada (STL, coordenadas LPS em mm).
import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common
import slicer
import vtk


def main(inp, out, params):
    import numpy as np
    vol = common.load_volume(inp)
    arr = slicer.util.arrayFromVolume(vol)
    mask = ((arr >= params['lower']) & (arr <= params['upper'])).astype(np.uint8)
    voxels = int(mask.sum())
    if voxels == 0:
        raise ValueError('nenhum voxel dentro do limiar')
    label = slicer.mrmlScene.AddNewNodeByClass('vtkMRMLLabelMapVolumeNode')
    label.CopyOrientation(vol)
    slicer.util.updateVolumeFromArray(label, mask)
    seg = slicer.mrmlScene.AddNewNodeByClass('vtkMRMLSegmentationNode')
    seg.SetReferenceImageGeometryParameterFromVolumeNode(vol)
    slicer.modules.segmentations.logic().ImportLabelmapToSegmentationNode(label, seg)
    seg.GetSegmentation().SetConversionParameter('Smoothing factor', str(params['smoothing']))
    seg.CreateClosedSurfaceRepresentation()
    seg_id = seg.GetSegmentation().GetNthSegmentID(0)
    try:  # Slicer 5.12+: devolve o polydata
        poly = vtk.vtkPolyData()
        poly.DeepCopy(seg.GetClosedSurfaceInternalRepresentation(seg_id))
    except TypeError:  # versões anteriores: preenche o polydata recebido
        poly = vtk.vtkPolyData()
        seg.GetClosedSurfaceInternalRepresentation(seg_id, poly)
    if poly.GetNumberOfPolys() == 0:
        raise ValueError('a superfície ficou vazia')
    regions = None
    if params['largest_only']:
        conn = vtk.vtkPolyDataConnectivityFilter()
        conn.SetInputData(poly)
        conn.SetExtractionModeToAllRegions()
        conn.Update()
        regions = conn.GetNumberOfExtractedRegions()
        conn.SetExtractionModeToLargestRegion()
        conn.Update()
        poly = conn.GetOutput()
    if params['decimate'] > 0 and poly.GetNumberOfPolys() > 2000:
        dec = vtk.vtkQuadricDecimation()
        dec.SetInputData(poly)
        dec.SetTargetReduction(params['decimate'])
        dec.Update()
        poly = dec.GetOutput()
    # RAS (Slicer) -> LPS (padrão DICOM/STL clínico)
    t = vtk.vtkTransform()
    t.Scale(-1, -1, 1)
    tf = vtk.vtkTransformPolyDataFilter()
    tf.SetInputData(poly)
    tf.SetTransform(t)
    tf.Update()
    norm = vtk.vtkPolyDataNormals()
    norm.SetInputData(tf.GetOutput())
    norm.ConsistencyOn()
    norm.AutoOrientNormalsOn()
    norm.Update()
    surface = norm.GetOutput()
    w = vtk.vtkSTLWriter()
    w.SetFileName(os.path.join(out, 'surface.stl'))
    w.SetInputData(surface)
    w.SetFileTypeToBinary()
    w.Write()
    mp = vtk.vtkMassProperties()
    mp.SetInputData(surface)
    mp.Update()
    sp = vol.GetSpacing()
    b = surface.GetBounds()
    return {
        'kind': 'threshold_surface', 'geometry': common.geometry(vol), 'params': params,
        'surface': {'file': 'surface.stl', 'coordinates': 'LPS_mm', 'points': surface.GetNumberOfPoints(),
                    'triangles': surface.GetNumberOfPolys(), 'area_mm2': round(mp.GetSurfaceArea(), 1),
                    'volume_mm3': round(mp.GetVolume(), 1), 'bounds_lps': [round(x, 2) for x in b],
                    'regions_before_filter': regions},
        'segment': {'voxels': voxels, 'volume_mm3': round(voxels * sp[0] * sp[1] * sp[2], 1)},
    }


common.run(main)
