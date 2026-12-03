# Find the slides changed on 2 Dec 2026 (by text) in each built deck and make contact sheets of their rendered pages.
import glob, os, sys
from pptx import Presentation
from PIL import Image, ImageDraw, ImageFont
ROOT = '/home/administrator/Documents/hrms/hcms/docs/presentations/humiq'
QA = ROOT + '/tools/.work/qa'
OUT = os.path.expanduser('~/.cache/humiq-recapture/fixes-1202/sheets')
WANT = {
    '03': ['The uploader cannot verify', 'A second HR person verifies', 'Common mistakes in HR operations', 'the uploader of a document sees Verify greyed out'],
    '04': ['Add designations', 'Define shifts', 'Create a work schedule', 'Schedule saved: assign it by rule', 'Create a holiday calendar', 'Add holidays and assign the calendar', 'Create a workflow', 'Settings and feature flags', 'Known defects to log before UAT starts', 'Comparing counts taken on different dates', 'F18, F45, F46'],
    '06': ['The operator provisions the internal tenant', 'Created like any customer', 'Running Markedge HR on HumIQ today'],
    '07': ['Recognise known defects', 'Verify is greyed out on a document', 'Greyed out, with the reason', 'Known defects and their workarounds'],
    '08': ['Where a second person is required', 'Two refusals that protect people'],
    '09': ['What is live, and what is not yet'],
    '11': ['Known-defect list shared', 'Go-live criteria (all required)', 'UAT-HR-03', 'UAT-RPT-02'],
    '12': ['Name the current gaps', 'Reports and export', 'Report builder: group and aggregate', 'Reports you may expect but will not find today', 'Known gaps: executive datasets'],
}
font = ImageFont.truetype('/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', 22)
for deck, keys in WANT.items():
    f = glob.glob(f'{ROOT}/{deck}-*.pptx')[0]
    p = Presentation(f)
    hits = []
    for i, s in enumerate(p.slides, 1):
        txt = ' '.join(sh.text_frame.text for sh in s.shapes if sh.has_text_frame)
        for sh in s.shapes:
            if sh.has_table: txt += ' ' + ' '.join(c.text for r in sh.table.rows for c in r.cells)
        if any(k in txt for k in keys): hits.append(i)
    print(deck, 'slides', hits)
    files = [f'{QA}/fix-{deck}/slides/s-{i:03d}.jpg' if os.path.exists(f'{QA}/fix-{deck}/slides/s-{i:03d}.jpg') else f'{QA}/fix-{deck}/slides/s-{i:02d}.jpg' for i in hits]
    files = [(i, x) for i, x in zip(hits, files) if os.path.exists(x)]
    if not files: print('  (not rendered yet)'); continue
    for k in range(0, len(files), 6):
        grp = files[k:k + 6]
        ims = [Image.open(x).convert('RGB') for _, x in grp]
        w = 1000; ims = [t.resize((w, int(t.height * w / t.width))) for t in ims]
        h = ims[0].height
        sheet = Image.new('RGB', (2 * w + 30, 3 * (h + 40) + 10), 'white'); d = ImageDraw.Draw(sheet)
        for j, (im, (n, _)) in enumerate(zip(ims, grp)):
            x = 10 + (j % 2) * (w + 10); y = 10 + (j // 2) * (h + 40)
            d.text((x, y), f'deck {deck} slide {n}', fill='black', font=font); sheet.paste(im, (x, y + 30))
        sheet.save(f'{OUT}/deck{deck}-{k // 6 + 1}.jpg', quality=85)
