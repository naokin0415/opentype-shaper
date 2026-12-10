#!/usr/bin/env python3
"""data/UseData.php 'ranges': HarfBuzz's USE categories over all of Unicode (not only the BMP).
    g++ -O1 -std=c++17 -I<harfbuzz>/src -DHAVE_CONFIG_H tools/use-dump.cc -o use-dump && ./use-dump > use_cats.txt
    python3 tools/make-use-data.py use_cats.txt <harfbuzz>/src/hb-ot-shaper-use-machine.hh
The other parts of data/UseData.php (decompositions, compositions, combining and general classes) are kept."""
import re, subprocess, sys, json
cats = dict((int(v), k) for k, v in re.findall(r'define use_syllable_machine_ex_(\w+) (\d+)u', open(sys.argv[2]).read()))
cps = sorted((int(u, 16), cats[int(c)]) for u, c in (l.split() for l in open(sys.argv[1])))
ranges = []
for u, k in cps:
    if ranges and ranges[-1][1] == u - 1 and ranges[-1][2] == k: ranges[-1][1] = u
    else: ranges.append([u, u, k])
path = 'data/UseData.php'
old = json.loads(subprocess.run(['php', '-r', 'echo json_encode(require "' + path + '");'], capture_output=True, text=True).stdout)
bmp_old = [r for r in old['ranges']]; bmp_new = [r for r in ranges if r[1] <= 0xFFFF]
print(f'{len(ranges)} ranges ({len(ranges) - len(bmp_new)} beyond the BMP); BMP part same as before: {bmp_old == bmp_new}')
src = open(path, encoding='utf-8').read()
i = src.index("return ['ranges'=>["); j = src.index("\n", i)
src = src[:i] + "return ['ranges'=>[" + ','.join(f"[{a},{b},'{k}']" for a, b, k in ranges) + "]," + src[j:]
src = src.replace('(ranges of non-OTHER code points, BMP)', '(ranges of non-OTHER code points, all of Unicode; tools/make-use-data.py)')
open(path, 'w', encoding='utf-8').write(src)
