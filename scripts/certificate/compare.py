#!/usr/bin/env python3
"""Visual regression: original PDF vs generated PDF at the same size/resolution.
Static areas must be (near) pixel-identical; dynamic text boxes and the QR region are excluded.
Usage: compare.py ORIGINAL.pdf GENERATED.pdf OUTDIR [QR_TEXT_EXPECTED]"""
import sys, os
import pypdfium2 as pdfium
from PIL import Image, ImageChops, ImageDraw
import numpy as np
orig, gen, out = sys.argv[1:4]
os.makedirs(out, exist_ok=True)
S = 300 / 72  # 300 dpi
def render(p):
    pg = pdfium.PdfDocument(p)[0]
    return pg.get_size(), pg.render(scale=S).to_pil().convert('RGB')
(ow, oh), a = render(orig); (gw, gh), b = render(gen)
print('page size orig', ow, oh, 'gen', gw, gh, 'match', abs(ow - gw) < .01 and abs(oh - gh) < .01)
# dynamic regions in PDF points (x0, y0, x1, y1), top-left origin
dyn = {'verify': (60, 48, 230, 72), 'issue': (625, 48, 800, 72), 'name': (250, 247, 595, 281), 'course': (150, 309, 700, 337),
       'father': (418, 340, 760, 360), 'mother': (424, 359, 760, 379), 'dob': (412, 378, 700, 399), 'qr': (700, 72, 790, 158)}
mask = Image.new('L', a.size, 0); d = ImageDraw.Draw(mask)
for r in dyn.values(): d.rectangle([r[0] * S, r[1] * S, r[2] * S, r[3] * S], fill=255)
diff = ImageChops.difference(a, b).convert('L')
arr = np.array(diff); m = np.array(mask) == 0
static = arr[m]
bad = (static > 24).sum()
print('static pixels', static.size, 'differing >24:', int(bad), 'ratio %.6f' % (bad / static.size), 'max', int(static.max()))
vis = Image.fromarray(np.where(m, arr, 0).astype('uint8')).point(lambda x: 255 if x > 24 else 0)
vis.save(out + '/static-diff.png')
side = Image.new('RGB', (a.width, a.height * 2 + 20), 'white'); side.paste(a, (0, 0)); side.paste(b, (0, a.height + 20))
side.resize((side.width // 2, side.height // 2)).save(out + '/side-by-side.png')
b.save(out + '/generated-300dpi.png'); a.save(out + '/original-300dpi.png')
sys.exit(0 if bad / static.size < 0.0005 else 1)
