#!/bin/bash
# render.sh <deck.pptx> <name> — PDF + per-slide JPEGs + 2-column contact sheets (6 slides each) in .work/qa/<name>/
set -e
T=$(cd "$(dirname "$0")" && pwd)
OUT="$T/qa/$2"; rm -rf "$OUT"; mkdir -p "$OUT/slides"
cp "$1" "$OUT/deck.pptx"
cd "$OUT"
timeout 1500 /snap/bin/libreoffice -env:UserInstallation=file://$T/lo-$2 --headless --convert-to pdf deck.pptx >/dev/null 2>&1
pdftoppm -jpeg -r 96 deck.pdf slides/s
N=$(ls slides | wc -l)
python3 - "$OUT" <<'PY'
import sys, glob
from PIL import Image, ImageDraw, ImageFont
out = sys.argv[1]
files = sorted(glob.glob(out + '/slides/*.jpg'))
font = ImageFont.truetype('/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', 22)
for k in range(0, len(files), 6):
    group = files[k:k+6]
    thumbs = [Image.open(f).convert('RGB') for f in group]
    w = 1000; ims = [t.resize((w, int(t.height * w / t.width))) for t in thumbs]
    h = ims[0].height
    sheet = Image.new('RGB', (2 * w + 30, 3 * (h + 40) + 10), 'white')
    d = ImageDraw.Draw(sheet)
    for i, im in enumerate(ims):
        x = 10 + (i % 2) * (w + 10); y = 10 + (i // 2) * (h + 40)
        d.text((x, y), f'slide {k + i + 1}', fill='black', font=font)
        sheet.paste(im, (x, y + 30)); d.rectangle([x, y + 30, x + w, y + 30 + h], outline='#888')
    sheet.save(f'{out}/sheet-{k // 6 + 1:02d}.jpg', quality=82)
PY
echo "$OUT: $N slides, $(ls $OUT/sheet-*.jpg | wc -l) sheets"
