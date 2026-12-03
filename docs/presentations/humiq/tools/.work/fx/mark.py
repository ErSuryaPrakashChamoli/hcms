# Draw the recorded callout boxes onto a copy of a captured picture (to check the boxes), output to the scratchpad.
import json, sys, os
from PIL import Image, ImageDraw, ImageFont
man, name, out = sys.argv[1], sys.argv[2], sys.argv[3]
e = [x for x in json.load(open(man)) if x['name'] == name][0]
im = Image.open(os.path.join('../screenshots', name + '.png')).convert('RGB')
d = ImageDraw.Draw(im); f = ImageFont.truetype('/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', 36)
for c in e['callouts']:
    d.rectangle([c['x'], c['y'], c['x'] + c['w'], c['y'] + c['h']], outline='#D97706', width=6)
    d.ellipse([c['x'] - 50, c['y'] - 10, c['x'] - 6, c['y'] + 34], fill='#D97706'); d.text((c['x'] - 38, c['y'] - 8), c['n'], fill='white', font=f)
print(name, im.size, 'callouts', [(c['n'], c['label']) for c in e['callouts']], 'missing', e['missing_callouts'], 'errors', e['page_errors'][:2])
im.thumbnail((1600, 1600)); im.save(out)
