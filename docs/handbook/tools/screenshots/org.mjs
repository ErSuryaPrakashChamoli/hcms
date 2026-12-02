// Capture runner for area `org` (chapter modules/06-organisation-workforce-and-assets.md); steps live in ./org/.
// Every step writes the handbook's final file names (org-01 … org-22).
//   node org.mjs            read-only captures: a (org map, designer), b (companies), d (setup), i (legal entities,
//                           establishments; Tenant Super Admin, see i.mjs), g (workforce), h (assets)
//   node org.mjs --create   first creates the example records on a fresh showcase database, then captures:
//                           e scenario (EX-GROWTH, org-16), e plan (EX-FY27), f line (a New position line on EX-FY27),
//                           f position (EX-DATA-01). Codes are unique, so creating twice is refused.
// Arguments starting with --password-file= are passed on to i.mjs.
import { execFileSync } from 'node:child_process';
const dir = new URL('./org/', import.meta.url).pathname;
const pass = process.argv.filter((a) => a.startsWith('--password-file='));
const steps = [];
if (process.argv.includes('--create')) steps.push(['e.mjs', 'scenario'], ['e.mjs', 'plan'], ['f.mjs', 'line'], ['f.mjs', 'position']);
steps.push(['a.mjs'], ['b.mjs'], ['d.mjs'], ['i.mjs', ...pass], ['g.mjs'], ['h.mjs']);
for (const [step, ...args] of steps) {
  console.log('== ' + [step, ...args.map((a) => (a.startsWith('--password-file=') ? '--password-file=…' : a))].join(' '));
  execFileSync('node', [dir + step, ...args], { stdio: 'inherit', cwd: dir });
}
