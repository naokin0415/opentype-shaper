#!/usr/bin/env python3
"""data/VowelConstraints.php from HarfBuzz's hb-ot-shaper-vowel-constraints.cc (prohibited vowel sequences: a dotted circle
is inserted after the first character, or after the second one for three-character rules).
    python3 tools/make-vowel-constraints.py path/to/harfbuzz/src/hb-ot-shaper-vowel-constraints.cc"""
import re, sys, os
src = open(sys.argv[1]).read()
TAG = {'DEVANAGARI': 'deva', 'BENGALI': 'beng', 'GURMUKHI': 'guru', 'GUJARATI': 'gujr', 'ORIYA': 'orya', 'TAMIL': 'taml', 'TELUGU': 'telu',
       'KANNADA': 'knda', 'MALAYALAM': 'mlym', 'SINHALA': 'sinh', 'BRAHMI': 'brah', 'KHOJKI': 'khoj', 'KHUDAWADI': 'sind', 'TIRHUTA': 'tirh', 'MODI': 'modi', 'TAKRI': 'takr'}
X = r'0x([0-9A-F]+)u'
parts = re.split(r'\n    case HB_SCRIPT_(\w+):', src)
out = {}
for k in range(1, len(parts), 2):
    rules = out.setdefault(TAG[parts[k]], {}); body = parts[k + 1].split('\n    default:')[0]
    add = lambda a, b, v=True: rules.setdefault(a, {}).__setitem__(b, v) if v is not True else rules.setdefault(a, {}).setdefault(b, True)
    # whole-script tests without a switch: if (A == cur () && B == cur (1)) ...
    for a, b in re.findall(r'if \(' + X + r' == buffer->cur \(\)\.codepoint &&\s*' + X + r' == buffer->cur \(1\)\.codepoint\)', body): add(int(a, 16), int(b, 16))
    m = re.search(r'switch \(buffer->cur \(\)\.codepoint\)\s*\{(.*)\n\t\}', body, re.S)
    if not m: continue
    for group in re.split(r'(?m)^\t    break;', m.group(1)):
        head = re.search(r'(?m)^\t  ((?:case 0x[0-9A-F]+u: ?)+)', group)
        if not head: continue
        firsts = [int(x, 16) for x in re.findall(X, head.group(1))]
        three = re.findall(r'if \(' + X + r' == buffer->cur \(1\)\.codepoint &&\s*buffer->idx \+ 2 < count &&\s*' + X + r' == buffer->cur \(2\)\.codepoint\)', group)
        sm = re.search(r'switch \(buffer->cur \(1\)\.codepoint\)\s*\{(.*?)\}', group, re.S)
        seconds = [int(x, 16) for x in re.findall(r'case ' + X + ':', sm.group(1))] if sm else [int(x, 16) for x in re.findall(r'matched = ' + X + r' == buffer->cur \(1\)\.codepoint', group)]
        for a in firsts:
            for b, c in three: add(a, int(b, 16), [int(c, 16)])
            for b in seconds: add(a, b)
import os as _os
hbv = __import__('re').search(r'HB_VERSION_STRING "([^"]+)"', open(_os.path.join(_os.path.dirname(sys.argv[1]), 'hb-version.h')).read()).group(1)
lines = ['<?php', '// Prohibited vowel sequences, by script: a dotted circle is inserted after the first character, or after the second for', '// three-character rules. From HarfBuzz ' + hbv + ' hb-ot-shaper-vowel-constraints.cc by tools/make-vowel-constraints.py.', '// [first => [second => true | [third]]]', 'return [']
for tag, rules in out.items():
    lines.append(f"\t'{tag}' => [")
    for a in sorted(rules):
        lines.append(f'\t\t0x{a:04X} => [' + ', '.join(f'0x{b:04X} => ' + ('true' if v is True else f'[0x{v[0]:04X}]') for b, v in sorted(rules[a].items())) + '],')
    lines.append('\t],')
open(os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'data', 'VowelConstraints.php'), 'w').write('\n'.join(lines + ['];']) + '\n')
print({t: sum(len(v) for v in r.values()) for t, r in out.items()})
