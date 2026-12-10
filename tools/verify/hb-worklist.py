#!/usr/bin/env python3
"""Worklist for following a new HarfBuzz version: the functions changed between two HarfBuzz source trees, in the files
docs/HARFBUZZ_MAP.md names, each with the map rows that mention it (the port's counterpart and status).
usage: hb-worklist.py <old harfbuzz tree> <new harfbuzz tree> <docs/HARFBUZZ_MAP.md> > worklist.md"""
import re, subprocess, sys, os
old, new, mapf = sys.argv[1:4]
rows = [l for l in open(mapf, encoding='utf-8') if l.startswith('| ') and not l.startswith('| HarfBuzz')]
files = set(re.findall(r'(hb-[a-z0-9-]+\.(?:cc|hh))', open(mapf, encoding='utf-8').read()))
files |= {'hb-ot-layout-gsubgpos.hh', 'hb-ot-shape.cc', 'hb-ot-shape-normalize.cc', 'hb-ot-shape-fallback.cc', 'hb-ot-layout-common.hh', 'hb-buffer.cc', 'hb-buffer.hh', 'hb-ot-layout.hh', 'hb-ot-shaper.hh', 'hb-ot-kern-table.hh', 'hb-ot-cmap-table.hh'}
for d in ('OT/Layout/GSUB', 'OT/Layout/GPOS', 'OT/Layout/Common'):
    p = os.path.join(new, 'src', d)
    if os.path.isdir(p): files |= {os.path.join(d, f) for f in os.listdir(p)}
print(f'# HarfBuzz changes to port\n\n{old} -> {new}\n')
total = 0
for f in sorted(files):
    a, b = os.path.join(old, 'src', f), os.path.join(new, 'src', f)
    if not os.path.exists(a) and not os.path.exists(b): continue
    d = subprocess.run(['diff', '-u', '-p', a if os.path.exists(a) else '/dev/null', b if os.path.exists(b) else '/dev/null'], capture_output=True, text=True).stdout
    if not d: continue
    newlines = open(b, encoding='utf-8', errors='replace').read().split('\n') if os.path.exists(b) else []
    sig = re.compile(r'^\s*(?:template\s*<.*>\s*)?(?:static\s+|inline\s+|constexpr\s+|virtual\s+)*[\w:<>,\*&\s]*?\b([A-Za-z_]\w*)\s*\([^;{]*\)?\s*(?:const\s*)?(?:\{|$)')
    skipwords = ('if', 'for', 'while', 'switch', 'return', 'sizeof', 'TRACE', 'return_trace', 'hb_')
    added = sum(1 for l in d.split('\n') if l.startswith('+') and not l.startswith('+++')); removed = sum(1 for l in d.split('\n') if l.startswith('-') and not l.startswith('---'))
    funcs, other = [], []
    for m in re.finditer(r'^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@', d, re.M):
        n = int(m.group(1)) - 1; name = None
        for k in range(min(n + 3, len(newlines) - 1), -1, -1):
            line = newlines[k]; mm = sig.match(line)
            if not mm or mm.group(1) in skipwords or line.strip().startswith(('//', '*', '#')): continue
            nm = mm.group(1)
            if nm.isupper() or nm.startswith('hb_') or nm in ('memmove', 'memcpy', 'memset', 'likely', 'unlikely', 'assert'): continue
            if line.rstrip().endswith(';') or re.search(r'(^|[^=!<>])=[^=]|\breturn\b', line.split('(')[0]): continue
            nxt = newlines[k + 1].strip() if k + 1 < len(newlines) else ''
            if '{' not in line and not nxt.startswith(('{', ':')) and not line.rstrip().endswith((',', '(')) and 'const' not in line.split(')')[-1]: continue
            name = nm; break
        name = name or '(file scope)'
        nonshaping = re.match(r'(subset|serialize|sanitize|closure|collect_|intersects|copy|get_size|dump|_should_drop|remap|prune|_subset)', name)
        (other if nonshaping else funcs).append(name) if name not in funcs + other else None
    hunks = funcs + other
    total += 1
    print(f'## {f}  (+{added} -{removed})\n')
    for fn in other: print(f'- (not shaping) `{fn}`')
    for fn in funcs:
        stem = re.sub(r'^hb-ot-|^hb-|-table$|\.(cc|hh)$', '', os.path.basename(f)).replace('Format', '').lower()
        generic = fn in ('apply', 'dispatch', 'cmp', 'get', 'clear', 'apply_value', 'accelerator_t', '(file scope)')
        hit = [r.split('|')[2].strip() + ' — ' + r.split('|')[3].strip() for r in rows
               if fn and re.search(r'\b' + re.escape(fn) + r'\b', r) and (not generic or re.sub(r'[0-9_]+', '', stem)[:5] in r.lower())]
        print(f'- [ ] `{fn}`' + (f'  → port: {"; ".join(hit)[:200]}' if hit else '  → no map row (new, or not ported)'))
    print()
print(f'{total} files changed')
