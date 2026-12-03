# python3 .work/ms.py <regex> [full] — summarise manifest entries whose name matches
import json, glob, re, sys, os
pat = re.compile(sys.argv[1]); full = len(sys.argv) > 2
for f in sorted(glob.glob('manifests/*.json')):
    for e in json.load(open(f)):
        if not pat.search(e['name']): continue
        ok = os.path.exists('../' + e['file'])
        co = ', '.join(f"{c['n']}:{c.get('label') or ''}" for c in e.get('callouts', []))
        print(f"{'' if ok else '!MISSING '}{e['name']} [{e['status'][:12]}] decks={e.get('deck')}")
        print(f"    screen: {e['screen']} | action: {e['action']}")
        print(f"    expected: {e['expected']}" + (f" | note: {e['note']}" if e.get('note') else ''))
        if co: print(f"    callouts: {co}")
        if full and e.get('prereq'): print(f"    prereq: {e['prereq']}")
