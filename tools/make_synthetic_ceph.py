"""Telerradiografia lateral SINTÉTICA (desenho esquemático) para testar a cefalometria.
Não representa paciente; contornos aproximados de crânio, maxila, mandíbula e incisivos."""
import sys
from PIL import Image, ImageDraw, ImageFilter

out = sys.argv[1]
W, H = 1200, 1400
im = Image.new('L', (W, H), 8)
d = ImageDraw.Draw(im)
d.ellipse([120, 60, 900, 760], outline=150, width=26)                    # calota
d.ellipse([300, 330, 420, 420], outline=200, width=10)                   # sela túrcica
d.ellipse([720, 330, 860, 470], outline=120, width=8)                    # órbita
d.ellipse([170, 520, 230, 580], fill=60, outline=170, width=6)           # meato
d.polygon([(560, 600), (930, 560), (960, 640), (600, 680)], fill=110)    # maxila/palato
d.line([(900, 380), (940, 560)], fill=170, width=18)                     # nariz ósseo / násio
d.polygon([(330, 700), (420, 1080), (880, 1160), (930, 1020), (870, 900), (600, 930), (430, 700)], fill=120)  # mandíbula
d.polygon([(900, 640), (925, 810), (945, 810), (930, 640)], fill=230)    # incisivo superior
d.polygon([(860, 960), (905, 800), (925, 805), (885, 965)], fill=220)    # incisivo inferior
for x in range(600, 880, 46):
    d.rectangle([x, 690, x + 34, 780], fill=200); d.rectangle([x, 800, x + 34, 890], fill=190)
d.text((40, H - 60), 'SINTETICO - GO Vision - sem paciente', fill=255)
im = im.filter(ImageFilter.GaussianBlur(2))
im.save(out)
print(out, im.size)
