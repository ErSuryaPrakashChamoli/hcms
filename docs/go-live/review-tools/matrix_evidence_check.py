"""Cross-check HUMIQ_CAPABILITY_MATRIX.md against a commit and a full-suite run.

For every row: the test files it cites exist at the commit and ran without a failure, error or skip in the run; the
classes it cites as code evidence are declared at the commit.

Usage (from the repository root):
    python3 -I docs/go-live/review-tools/matrix_evidence_check.py <commit> <folder with the run's JUnit XML files>
The JUnit files come from: vendor/bin/pest --testsuite=Unit,Feature --shard=N/24 --log-junit <folder>/shard-N.xml
"""
import collections, glob, json, re, subprocess, sys
import xml.etree.ElementTree as ET

commit, junit_dir = sys.argv[1], sys.argv[2]
matrix = subprocess.run(['git', 'show', f'{commit}:docs/go-live/HUMIQ_CAPABILITY_MATRIX.md'], capture_output=True, text=True, check=True).stdout
files = set(subprocess.run(['git', 'ls-tree', '-r', '--name-only', commit], capture_output=True, text=True, check=True).stdout.split())
STATUSES = ('Complete and verified', 'Implemented but not fully verified', 'Partially implemented', 'Not implemented',
            'Blocked by an external dependency', 'Requires authorised production action')
SKIP_SECTIONS = ('Summary', 'Status definitions', 'The eight rows', 'Complete rows')

rows, section = [], None
for line in matrix.splitlines():
    heading = re.match(r'^##+ (.+)$', line)
    if heading:
        section = heading.group(1).strip()
        continue
    if section and not section.startswith(SKIP_SECTIONS) and line.startswith('|') and not line.startswith('|---'):
        cells = [c.strip() for c in line.strip('|').split('|')]
        if len(cells) >= 3 and cells[1] in STATUSES:
            rows.append((section, cells[0], cells[1], cells[2]))

ran = collections.defaultdict(lambda: [0, 0])  # file -> [tests, failed/errored/skipped]
for path in glob.glob(f'{junit_dir}/*.xml'):
    for case in ET.parse(path).iter('testcase'):
        name = re.sub(r'^.*?/(tests/)', r'\1', case.get('file') or '').split('::')[0]
        ran[name][0] += 1
        if any(case.find(k) is not None for k in ('failure', 'error', 'skipped')):
            ran[name][1] += 1

cited_tests, cited_classes, problems = set(), set(), []
for section, capability, status, evidence in rows:
    tests = re.findall(r'`(tests/[^`*]+?\.php)`', evidence)
    if not tests and '`tests/' not in evidence:
        problems.append(f'{section} / {capability}: no test file cited')
    for test in tests:
        cited_tests.add(test)
        if test not in files:
            problems.append(f'{section} / {capability}: {test} does not exist at {commit}')
        elif test.startswith('tests/MySql/'):
            continue  # runs in the concurrency suite, not in the Unit + Feature run
        elif ran[test][0] == 0:
            problems.append(f'{section} / {capability}: {test} did not run')
        elif ran[test][1]:
            problems.append(f'{section} / {capability}: {test} has {ran[test][1]} failed, errored or skipped tests')
    for token in re.findall(r'`([^`]+)`', evidence.split('·')[0]):
        name = token.split('::')[0].split('(')[0].strip()
        if re.fullmatch(r'[A-Z][A-Za-z0-9]+', name):
            cited_classes.add(name)

basenames = {f.rsplit('/', 1)[1][:-4] for f in files if f.endswith('.php')}
for name in sorted(cited_classes - basenames):
    found = subprocess.run(['git', 'grep', '-qE', rf'(class|enum|trait|interface)\s+{name}\b', commit, '--', 'app', 'config', 'database'])
    if found.returncode != 0:
        problems.append(f'class {name} is not declared at {commit}')

print(json.dumps({
    'commit': commit, 'rows': len(rows), 'test_files_cited': len(cited_tests), 'classes_cited': len(cited_classes),
    'testcases_in_run': sum(v[0] for v in ran.values()), 'problems': problems,
}, indent=1))
sys.exit(1 if problems else 0)
