"""Gera DICOMs sintéticos (sem dados reais) para testar importação e visualizador.

Uso: python make_synthetic_dicom.py <pasta_saida>
"""
import sys, datetime
import numpy as np
from pydicom.dataset import Dataset, FileMetaDataset
from pydicom.uid import ExplicitVRLittleEndian, generate_uid, SecondaryCaptureImageStorage

DX_STORAGE = "1.2.840.10008.5.1.4.1.1.1.1"      # Digital X-Ray (For Presentation)
IO_STORAGE = "1.2.840.10008.5.1.4.1.1.1.3"      # Digital Intra-Oral X-Ray (For Presentation)


def tooth_field(h, w, teeth, rng):
    yy, xx = np.mgrid[0:h, 0:w]
    img = 900 + 120 * np.sin(xx / 37.0) + rng.normal(0, 18, (h, w))
    for cx, cy, rw, rh in teeth:
        crown = ((xx - cx) / rw) ** 2 + ((yy - cy) / rh) ** 2 < 1
        img[crown] += 1500
        root = (np.abs(xx - cx) < rw * 0.35) & (yy > cy) & (yy < cy + rh * 2.4)
        img[root] += 1100
        canal = (np.abs(xx - cx) < 3) & (yy > cy) & (yy < cy + rh * 2.3)
        img[canal] -= 700
    return np.clip(img, 0, 4095).astype(np.uint16)


def make(path, sop_class, modality, rows, cols, spacing, teeth, desc, seed):
    rng = np.random.default_rng(seed)
    meta = FileMetaDataset()
    meta.MediaStorageSOPClassUID = sop_class
    meta.MediaStorageSOPInstanceUID = generate_uid()
    meta.TransferSyntaxUID = ExplicitVRLittleEndian
    ds = Dataset()
    ds.file_meta = meta
    ds.SOPClassUID = sop_class
    ds.SOPInstanceUID = meta.MediaStorageSOPInstanceUID
    ds.StudyInstanceUID = generate_uid()
    ds.SeriesInstanceUID = generate_uid()
    ds.PatientName = "FICTICIO^SINTETICO"
    ds.PatientID = "SINT-0001"
    ds.PatientBirthDate = ""
    ds.PatientSex = ""
    ds.StudyDate = datetime.date(2026, 11, 20).strftime("%Y%m%d")
    ds.Modality = modality
    ds.SeriesDescription = desc
    ds.Manufacturer = "GO Vision sintetico"
    ds.PixelSpacing = [spacing, spacing]
    ds.ImagerPixelSpacing = [spacing, spacing]
    ds.PresentationIntentType = "FOR PRESENTATION"
    ds.Rows, ds.Columns = rows, cols
    ds.SamplesPerPixel = 1
    ds.PhotometricInterpretation = "MONOCHROME2"
    ds.BitsAllocated, ds.BitsStored, ds.HighBit = 16, 12, 11
    ds.PixelRepresentation = 0
    ds.WindowCenter, ds.WindowWidth = 2000, 3600
    ds.PixelData = tooth_field(rows, cols, teeth, rng).tobytes()
    ds.save_as(path, enforce_file_format=True)


out = sys.argv[1]
make(f"{out}/sintetica-periapical.dcm", IO_STORAGE, "IO", 640, 480, 0.04,
     [(150, 210, 70, 95), (320, 200, 75, 100)], "Periapical sintetica regiao 36-37", 1)
make(f"{out}/sintetica-panoramica.dcm", DX_STORAGE, "DX", 700, 1500, 0.1,
     [(200 + i * 75, 300 if i % 2 else 320, 28, 55) for i in range(15)], "Panoramica sintetica", 2)
print("ok")
