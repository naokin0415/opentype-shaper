#!/usr/bin/env python3
"""tests/fixtures/scripts/*.ttf: the fonts of tests/fixtures/scripts/texts.json (tools/make-script-fixtures.php) subset to
the characters of their test strings, with every layout feature and table kept (glyph closure), so that ScriptsTest
can compare the library with HarfBuzz compiled to PHP on small files.
    python3 -I tools/make-script-fixtures.py <directory with the fonts>..."""
import sys, os, json
sys.modules['uharfbuzz'] = None
from fontTools import subset
from fontTools.ttLib import TTFont
here = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'tests', 'fixtures', 'scripts')
texts = json.load(open(os.path.join(here, 'texts.json'), encoding='utf-8'))
dirs = sys.argv[1:]
for name, d in texts.items():
    src = next((os.path.join(x, name) for x in dirs if os.path.exists(os.path.join(x, name))), None)
    if not src: sys.exit('missing ' + name)
    cps = sorted({ord(c) for t in d['texts'] for c in t} | {0x25CC, 0x20})
    opt = subset.Options(); opt.layout_features = ['*']; opt.layout_scripts = ['*']; opt.name_IDs = ['*']; opt.notdef_outline = True
    opt.glyph_names = True; opt.hinting = False; opt.drop_tables = []; opt.legacy_kern = True; opt.prune_unicode_ranges = False
    f = TTFont(src); s = subset.Subsetter(opt); s.populate(unicodes=cps); s.subset(f)
    f.save(os.path.join(here, name))
print(len(texts), 'fonts in', os.path.normpath(here))
