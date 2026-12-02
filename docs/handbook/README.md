# HumIQ Customer Handbook — build

| File | What it is |
|---|---|
| `HumIQ-Customer-Handbook.pdf` | The consolidated handbook (A4): cover, contents with page numbers, all chapters, screenshots and flowcharts, PDF bookmarks. Sized for sharing (screenshots as JPEG at 1280 px); `--tagged` also builds an accessibility-tagged copy |
| `HumIQ-Customer-Handbook.html` | The same handbook for a browser. It loads screenshots from `../assets/screenshots/`, so keep the `docs` folder structure when you share it |
| `tools/` | The build (`build.mjs`, `handbook.css`) and the screenshot capture scripts (`screenshots/`) |

The Markdown chapters in `../customer-guide/` are the source. Never edit the HTML or PDF by hand.

## Rebuild the handbook

Requirements: Node.js 22, Python 3 with Pillow (used to downscale screenshots for the PDF), the application's own
Playwright Chromium (`npx playwright install chromium` at the repository root, once), and internet access for the Google
Fonts the handbook uses (without it the fallback fonts are used).

```bash
cd docs/handbook/tools
npm ci            # marked, mermaid and pdfjs-dist, pinned in tools/package.json (separate from the application)
node build.mjs    # or: --no-pdf (HTML only), --tagged (also an accessibility-tagged PDF, about 40 % larger)
```

The build:

1. reads the chapters in order (1–12, with the module chapters as 5.1–5.9);
2. renders every Mermaid block to SVG (`../assets/diagrams/`) and writes the generated
   `../customer-guide/08-workflow-diagrams.md` (all flowcharts with their sources);
3. converts Markdown to HTML (figures and captions, numbered per chapter; status badges; callouts; internal links
   between chapters become in-document links);
4. writes `HumIQ-Customer-Handbook.html`;
5. prints the PDF with Chromium twice: the first pass finds the page of every heading, the second writes the page
   numbers into the contents.

It prints the number of diagrams (and any Mermaid errors), chapters, images used and missing images. Scratch output
goes to `tools/.work/` (gitignored), including `artifact/`, a variant with its images beside it for publishing as a
web page.

## Re-capture screenshots

Screenshots are genuine captures from a **disposable** demonstration database with fictional people only. Never point
the scripts at a real tenant.

```bash
# 1. a disposable database (the seeder refuses any database whose name does not end in _showcase, and production)
DB_DATABASE=hcm_docs_showcase php artisan migrate --force
DB_DATABASE=hcm_docs_showcase php artisan db:seed --class=UxShowcaseSeeder --force

# 2. serve it on its own port, with the array cache (so the sign-in limiter does not throttle the personas)
DB_DATABASE=hcm_docs_showcase CACHE_STORE=array SESSION_COOKIE=humiq_docs_session \
  php artisan serve --host=127.0.0.1 --port=8097

# 3. run the capture script of the area you changed (screenshots are written to docs/assets/screenshots)
node docs/handbook/tools/screenshots/time.mjs
```

- `screenshots/lib.mjs` signs the showcase personas in (the seeder's fixture password, valid on `*_showcase`
  databases only), captures at 1440 × 900 with 1.5× pixel density, and draws numbered callouts on real elements.
- The Tenant Super Admin persona (`admin@demo.local`) does not use the fixture password. `adm.mjs` and `org/i.mjs`
  (through `org.mjs`) need `--password-file=<path>`: a file holding that user's password on the disposable database.
  The password is read from the file, never printed and never shown in a screenshot.
- Each script writes the handbook's final file names and can capture single images (for example `node ws.mjs 07 11`,
  `node pay.mjs 04`, `node ppl-b.mjs 09,10`, `node time.mjs self`, `node time.mjs open`, `node grow.mjs grow-26`,
  `node svc.mjs 25`, `node ins.mjs b2` or `node ins.mjs d2`). Forms are opened, filled and cancelled.
- Example records: on a freshly seeded database, run `node org.mjs --create` once (scenario EX-GROWTH, plan EX-FY27
  with one line, position EX-DATA-01) and `node svc.mjs seed` once (a draft survey and one anonymous feedback item);
  after that, both scripts are read-only. For the Documents picture (ppl-10), run `node ppl-b.mjs seed-doc` once: Neha
  Kapoor (HR Manager) uploads one fictional document, "Address proof (guide example)", to Vikram Singh's record, so the
  picture can show that the uploader's **Verify** and **Reject** are switched off. `ppl-c.mjs` stages an employee import from `ppl-import-example.csv` only when
  Markedge has switched employee import on for the organisation; otherwise it captures **Admin › Data import**.
- SQLite allows one writer at a time: serve the disposable database with a single PHP worker, or pages can fail with
  "database is locked".
- After a re-capture, look at every image (and search the images for error pages), then rebuild the handbook.

## Where things are

| What | Where |
|---|---|
| Chapters | `docs/customer-guide/` |
| Screenshots | `docs/assets/screenshots/` (`qs-`, `ov-` quick start and overview; `ws-`, `ppl-`, `time-`, `pay-`, `grow-`, `org-`, `svc-`, `ins-`, `adm-` per module chapter) |
| Diagrams | `docs/assets/diagrams/` (generated) |
| Reports | `docs/reports/` (feature inventory, implementation status, documentation gaps) |
