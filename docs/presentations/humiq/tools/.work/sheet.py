# python3 .work/sheet.py out.png file1.png file2.png ...  — contact sheet, 3 columns, labelled
import sys
from PIL import Image, ImageDraw, ImageFont
out, files = sys.argv[1], sys.argv[2:]
W, cols = 720, 3
thumbs = []
for f in files:
    im = Image.open(f).convert('RGB'); r = W / im.width
    thumbs.append((f, im.resize((W, int(im.height * r)))))
rows = [thumbs[i:i+cols] for i in range(0, len(thumbs), cols)]
H = sum(max(t[1].height for t in row) + 34 for row in rows)
sheet = Image.new('RGB', (W * cols + 8 * (cols + 1), H + 8), 'white')
d = ImageDraw.Draw(sheet)
try: font = ImageFont.truetype('/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', 18)
except Exception: font = None
y = 4
for row in rows:
    x = 8
    for f, im in row:
        d.text((x, y), f.split('/')[-1][:60], fill='black', font=font)
        sheet.paste(im, (x, y + 26)); d.rectangle([x, y + 26, x + im.width, y + 26 + im.height], outline='#999')
        x += W + 8
    y += max(t[1].height for t in row) + 34
sheet.save(out, quality=80)
print(out, sheet.size)
