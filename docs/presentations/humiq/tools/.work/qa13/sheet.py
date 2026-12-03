# Contact sheets: 12 slides per sheet (3 x 4), labelled with the slide number.
import sys, glob, os
from PIL import Image, ImageDraw
src, out = sys.argv[1], sys.argv[2]
files = sorted(glob.glob(os.path.join(src, 's-*.jpg')))
os.makedirs(out, exist_ok=True)
per, cols = 12, 3
for k in range(0, len(files), per):
    ims = [Image.open(f) for f in files[k:k + per]]
    w, h = ims[0].size
    rows = (len(ims) + cols - 1) // cols
    sheet = Image.new('RGB', (cols * w + (cols + 1) * 8, rows * (h + 22) + (rows + 1) * 8), 'white')
    d = ImageDraw.Draw(sheet)
    for i, im in enumerate(ims):
        x = 8 + (i % cols) * (w + 8); y = 8 + (i // cols) * (h + 30)
        d.text((x, y), f'slide {k + i + 1}', fill='black')
        sheet.paste(im, (x, y + 14))
    sheet.save(os.path.join(out, f'sheet-{k // per + 1:02d}.jpg'), quality=85)
print(len(files), 'slides')
