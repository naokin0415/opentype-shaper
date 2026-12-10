#!/usr/bin/env python3
"""Collect HarfBuzz's shaping test cases that run without options the library lacks.
usage: collect-hb-tests.py <harfbuzz source tree> <out.json>
Code points are read as U+XXXX or bare hex (both occur in HarfBuzz's files)."""
import glob, json, os, shlex, sys
D = os.path.join(sys.argv[1], 'test', 'shape', 'data')
FORMAT_ONLY = {'--no-glyph-names', '--no-positions', '--no-clusters', '--ned', '--single-par', '--font-funcs=ot', '--show-flags', '--no-advances'}
cp = lambda u: int(u.strip()[2:] if u.strip().upper().startswith('U+') else u.strip(), 16)
tests = []; total = 0
for suite in sorted(os.listdir(D)):
    for tf in sorted(glob.glob(os.path.join(D, suite, 'tests', '*.tests'))):
        for n, line in enumerate(open(tf, encoding='utf-8', errors='replace'), 1):
            line = line.rstrip('\n')
            if not line.strip() or line.lstrip().startswith('#'): continue
            p = line.split(';')
            if len(p) < 4: continue
            total += 1
            font = os.path.normpath(os.path.join(os.path.dirname(tf), p[0].lstrip('@')))
            try: cps = [cp(u) for u in p[2].split(',') if u.strip()]
            except ValueError: continue
            toks = shlex.split(p[1].replace('--font-funcs ot', '--font-funcs=ot')) if p[1].strip() else []
            if [x for x in toks if x not in FORMAT_ONLY] or not os.path.isfile(font): continue
            tests.append({'suite': suite, 'file': os.path.basename(tf), 'line': n, 'font': font, 'cps': cps})
json.dump(tests, open(sys.argv[2], 'w'))
print(f'{len(tests)} of {total} cases runnable')
