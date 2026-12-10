#!/usr/bin/env python3
"""Small test fonts, one per OpenType structure or format that no real font in the test corpus exercises
(tests/fixtures/format-*.json). Needs fontTools.
    python3 tools/make-format-fonts.py            -> tests/fixtures/fonts/format-*.ttf/.otf and tests/fixtures/format-*.json
Then run `php tools/make-fixtures.php format-...` to record HarfBuzz's results as the expected output."""
import io, json, os, struct, sys
from fontTools.fontBuilder import FontBuilder
from fontTools.pens.ttGlyphPen import TTGlyphPen
from fontTools.pens.t2CharStringPen import T2CharStringPen
from fontTools.ttLib import TTFont, newTable

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, 'tests', 'fixtures')
BASES = ['g%d' % i for i in range(1, 9)]
MARKS = ['m1', 'm2']
ORDER = ['.notdef'] + BASES + MARKS + ['lig']
CMAP = {0x0E01 + i: g for i, g in enumerate(BASES)}
CMAP.update({0x0E31: 'm1', 0x0E34: 'm2', 0x0E2F: 'lig'})
for base in (0x0915, 0x1780, 0x0D9A): CMAP.update({base + i: g for i, g in enumerate(BASES)})   # Devanagari, Khmer, Sinhala consonants too
# characters for the HarfBuzz test-suite fixes: vowel letters and signs with prohibited sequences, Lao, dotted circle, Devanagari LLLA
CMAP.update({0x0B0F: 'g1', 0x0B57: 'm1', 0x0C3F: 'm1', 0x0C46: 'm2', 0x0C55: 'm2', 0x0C89: 'g2', 0x0CBE: 'm1', 0x0D07: 'g3', 0x0D57: 'm2',
             0x0D8B: 'g4', 0x0DDF: 'm1', 0x0D8F: 'g5', 0x0E81: 'g6', 0x0ECE: 'm1', 0x0EB3: 'm2', 0x0EB2: 'g7', 0x0ECD: 'm2', 0x25CC: 'g8',
             0x0933: 'g1', 0x093C: 'm1', 0x0934: 'lig', 0x0A85: 'g2', 0x0ABE: 'm1', 0x0AC5: 'm2', 0x1000: 'g3', 0x1030: 'm1', 0x1031: 'g4'})
THAI = 'กขคฆงจฉช'   # U+0E01.. -> g1..g8

def box(pen_cls, w, h, **kw):
    p = pen_cls(**kw) if kw else pen_cls(None)
    p.moveTo((50, 0)); p.lineTo((50, h)); p.lineTo((w - 50, h)); p.lineTo((w - 50, 0)); p.closePath()
    return p

def base_font(cff=False):
    fb = FontBuilder(1000, isTTF=not cff)
    fb.setupGlyphOrder(ORDER)
    fb.setupCharacterMap(CMAP)
    adv = {g: (0 if g in MARKS else 600) for g in ORDER}
    if cff:
        cs = {}
        for g in ORDER:
            p = T2CharStringPen(adv[g], None); p.moveTo((50, 0)); p.lineTo((50, 500)); p.lineTo((300, 500)); p.closePath(); cs[g] = p.getCharString()
        fb.setupCFF('FormatTest', {}, cs, {})
    else:
        gl = {}
        for g in ORDER:
            p = TTGlyphPen(None); p.moveTo((50, 0)); p.lineTo((50, 500)); p.lineTo((300, 500)); p.closePath(); gl[g] = p.glyph()
        fb.setupGlyf(gl)
    fb.setupHorizontalMetrics({g: (adv[g], 50) for g in ORDER})
    fb.setupHorizontalHeader(ascent=800, descent=-200)
    fb.setupNameTable({'familyName': 'FormatTest', 'styleName': 'Regular'})
    fb.setupOS2(fsType=0)
    fb.setupPost()
    return fb.font

GDEF = """<GDEF><Version value="0x00010000"/><GlyphClassDef>%s<ClassDef glyph="lig" class="2"/>%s</GlyphClassDef></GDEF>""" % (
    ''.join('<ClassDef glyph="%s" class="1"/>' % g for g in BASES), ''.join('<ClassDef glyph="%s" class="3"/>' % g for g in MARKS))

def gpos(lookups, feature_lookups='<LookupListIndex index="0" value="0"/>', required=None, script='thai'):
    req = '<ReqFeatureIndex value="1"/>' if required else '<ReqFeatureIndex value="65535"/>'
    feats = '<FeatureRecord index="0"><FeatureTag value="kern"/><Feature>%s</Feature></FeatureRecord>' % feature_lookups
    if required: feats += '<FeatureRecord index="1"><FeatureTag value="zzzz"/><Feature>%s</Feature></FeatureRecord>' % required
    return ('<GPOS><Version value="0x00010000"/><ScriptList><ScriptRecord index="0"><ScriptTag value="' + script + '"/><Script><DefaultLangSys>'
            + req + '<FeatureIndex index="0" value="0"/></DefaultLangSys></Script></ScriptRecord></ScriptList><FeatureList>' + feats
            + '</FeatureList><LookupList>' + lookups + '</LookupList></GPOS>')

def gsub(lookups, feature_lookups='<LookupListIndex index="0" value="0"/>', script='thai'):
    return ('<GSUB><Version value="0x00010000"/><ScriptList><ScriptRecord index="0"><ScriptTag value="' + script + '"/><Script><DefaultLangSys>'
            '<ReqFeatureIndex value="65535"/><FeatureIndex index="0" value="0"/></DefaultLangSys></Script></ScriptRecord></ScriptList><FeatureList>'
            '<FeatureRecord index="0"><FeatureTag value="ccmp"/><Feature>' + feature_lookups + '</Feature></FeatureRecord></FeatureList><LookupList>' + lookups + '</LookupList></GSUB>')

def multiple(idx, mapping):   # {glyph: [glyphs]} ; [] deletes the glyph, one glyph is a 1:1 substitution through MultipleSubst
    return ('<Lookup index="%d"><LookupType value="2"/><LookupFlag value="0"/><MultipleSubst index="0" Format="1">%s</MultipleSubst></Lookup>' % (
        idx, ''.join('<Substitution in="%s" out="%s"/>' % (k, ','.join(v)) for k, v in mapping.items())))

def ligature(idx, ligs, flag=0):   # [(components, ligature glyph)]
    by = {}
    for comps, lg in ligs: by.setdefault(comps[0], []).append((comps, lg))
    sets = ''.join('<LigatureSet glyph="%s">%s</LigatureSet>' % (first, ''.join('<Ligature components="%s" glyph="%s"/>' % (','.join(c[1:]), lg) for c, lg in v)) for first, v in by.items())
    return '<Lookup index="%d"><LookupType value="4"/><LookupFlag value="%d"/><LigatureSubst index="0" Format="1">%s</LigatureSubst></Lookup>' % (idx, flag, sets)

def single_sub(idx, mapping):
    return '<Lookup index="%d"><LookupType value="1"/><LookupFlag value="0"/><SingleSubst index="0">%s</SingleSubst></Lookup>' % (idx, ''.join('<Substitution in="%s" out="%s"/>' % kv for kv in mapping.items()))

def context3(idx, covs, records, flag=0):   # ContextSubst format 3: [[glyphs]], [(sequence index, lookup index)]
    return ('<Lookup index="%d"><LookupType value="5"/><LookupFlag value="%d"/><ContextSubst index="0" Format="3">%s%s</ContextSubst></Lookup>' % (
        idx, flag, ''.join('<Coverage index="%d">%s</Coverage>' % (i, ''.join('<Glyph value="%s"/>' % g for g in c)) for i, c in enumerate(covs)),
        ''.join('<SubstLookupRecord index="%d"><SequenceIndex value="%d"/><LookupListIndex value="%d"/></SubstLookupRecord>' % (i, si, li) for i, (si, li) in enumerate(records))))

def single(idx, glyphs, value='XAdvance="100"', fmt=4, flag=0):
    cov = ''.join('<Glyph value="%s"/>' % g for g in glyphs)
    return ('<Lookup index="%d"><LookupType value="1"/><LookupFlag value="%d"/><SinglePos index="0" Format="1"><Coverage>%s</Coverage>'
            '<ValueFormat value="%d"/><Value %s/></SinglePos></Lookup>') % (idx, flag, cov, fmt, value)

def dev(name, fmt):
    vals = {1: '[1, -1, 0]', 2: '[3, -4, 2]', 3: '[60, -70, 10]'}[fmt]
    return '<%s><StartSize value="10"/><EndSize value="12"/><DeltaFormat value="%d"/><DeltaValue value="%s"/></%s>' % (name, fmt, vals, name)

def mark_base(idx, base_anchor, mark_anchor, flag=0):
    return ('<Lookup index="%d"><LookupType value="4"/><LookupFlag value="%d"/><MarkBasePos index="0" Format="1">'
            '<MarkCoverage><Glyph value="m1"/></MarkCoverage><BaseCoverage>%s</BaseCoverage><ClassCount value="1"/>'
            '<MarkArray><MarkRecord index="0"><Class value="0"/>%s</MarkRecord></MarkArray>'
            '<BaseArray>%s</BaseArray></MarkBasePos></Lookup>') % (
        idx, flag, ''.join('<Glyph value="%s"/>' % g for g in BASES), mark_anchor,
        ''.join('<BaseRecord index="%d">%s</BaseRecord>' % (i, base_anchor.replace('INDEX', '0')) for i in range(len(BASES))))

CASES = {}
# ---- GPOS contextual positioning (type 7), formats 1, 2, 3: XAdvance +100 on the second glyph of g1 g2 (format 2: class {g1,g3} {g2})
CASES['format-gpos-context1'] = ('GPOS ContextPos format 1', gpos(
    '<Lookup index="0"><LookupType value="7"/><LookupFlag value="0"/><ContextPos index="0" Format="1"><Coverage><Glyph value="g1"/></Coverage>'
    '<PosRuleSet index="0"><PosRule index="0"><Input index="0" value="g2"/><PosLookupRecord index="0"><SequenceIndex value="1"/><LookupListIndex value="1"/></PosLookupRecord></PosRule></PosRuleSet></ContextPos></Lookup>'
    + single(1, ['g2'])), ['กข', 'ขก', 'กขกข', 'กคข', 'ก\u0e31ข'])
CASES['format-gpos-context2'] = ('GPOS ContextPos format 2', gpos(
    '<Lookup index="0"><LookupType value="7"/><LookupFlag value="0"/><ContextPos index="0" Format="2"><Coverage><Glyph value="g1"/><Glyph value="g3"/></Coverage>'
    '<ClassDef><ClassDef glyph="g1" class="1"/><ClassDef glyph="g3" class="1"/><ClassDef glyph="g2" class="2"/></ClassDef>'
    '<PosClassSet index="0"/><PosClassSet index="1"><PosClassRule index="0"><Class index="0" value="2"/><PosLookupRecord index="0"><SequenceIndex value="1"/><LookupListIndex value="1"/></PosLookupRecord></PosClassRule></PosClassSet>'
    '</ContextPos></Lookup>' + single(1, ['g2'])), ['กข', 'คข', 'ขก', 'กขคข', 'ฆข'])
CASES['format-gpos-context3'] = ('GPOS ContextPos format 3', gpos(
    '<Lookup index="0"><LookupType value="7"/><LookupFlag value="0"/><ContextPos index="0" Format="3">'
    '<Coverage index="0"><Glyph value="g1"/><Glyph value="g3"/></Coverage><Coverage index="1"><Glyph value="g2"/></Coverage>'
    '<PosLookupRecord index="0"><SequenceIndex value="0"/><LookupListIndex value="1"/></PosLookupRecord></ContextPos></Lookup>'
    + single(1, ['g1', 'g3'], 'XPlacement="-30" XAdvance="-60"', 5)), ['กข', 'คข', 'กค', 'ขกข'])
# ---- ValueRecord: Y advance and device tables (ignored by HarfBuzz without ppem/hinting), all fields
CASES['format-value-device'] = ('ValueRecord with YAdvance and X/Y placement and advance device tables (delta formats 1-3)', gpos(
    single(0, ['g1'], 'XPlacement="11" YPlacement="22" XAdvance="33" YAdvance="44"', 15)[:-len('</SinglePos></Lookup>')].replace('<Value ', '<Value ').replace('/></SinglePos>', '</SinglePos>')
    if False else
    '<Lookup index="0"><LookupType value="1"/><LookupFlag value="0"/><SinglePos index="0" Format="1"><Coverage><Glyph value="g1"/><Glyph value="g2"/></Coverage>'
    '<ValueFormat value="255"/><Value XPlacement="11" YPlacement="22" XAdvance="33" YAdvance="44">'
    + dev('XPlaDevice', 1) + dev('YPlaDevice', 2) + dev('XAdvDevice', 3) + dev('YAdvDevice', 1) + '</Value></SinglePos></Lookup>'), ['กขค', 'ข'])
# ---- Anchor formats 2 (contour point) and 3 (device tables)
CASES['format-anchor23'] = ('MarkBasePos with base anchors of format 2 and mark anchors of format 3', gpos(mark_base(0,
    '<BaseAnchor index="INDEX" Format="2"><XCoordinate value="250"/><YCoordinate value="700"/><AnchorPoint value="1"/></BaseAnchor>',
    '<MarkAnchor Format="3"><XCoordinate value="100"/><YCoordinate value="550"/>' + dev('XDeviceTable', 1) + dev('YDeviceTable', 3) + '</MarkAnchor>')),
    ['ก\u0e31', 'ข\u0e31ค', 'ค\u0e31\u0e31'])
# ---- cursive attachment with the RightToLeft flag, in left-to-right text
CASES['format-cursive-rtl'] = ('CursivePos with LookupFlag RightToLeft in left-to-right text', gpos(
    '<Lookup index="0"><LookupType value="3"/><LookupFlag value="1"/><CursivePos index="0" Format="1"><Coverage>%s</Coverage>%s</CursivePos></Lookup>' % (
        ''.join('<Glyph value="%s"/>' % g for g in BASES[:4]),
        ''.join(('<EntryExitRecord index="%d"><EntryAnchor Format="3"><XCoordinate value="0"/><YCoordinate value="%d"/>' + dev('XDeviceTable', 2) + '</EntryAnchor><ExitAnchor Format="1"><XCoordinate value="600"/><YCoordinate value="%d"/></ExitAnchor></EntryExitRecord>') % (i, 100 * i, 50 + 30 * i) for i in range(4)))),
    ['กขคฆ', 'กข', 'ขฆก'])
# ---- lookup flags IgnoreBaseGlyphs (pair of marks across a base) and IgnoreLigatures (pair across a ligature glyph)
pair = lambda idx, a, b, flag: ('<Lookup index="%d"><LookupType value="2"/><LookupFlag value="%d"/><PairPos index="0" Format="1"><Coverage><Glyph value="%s"/></Coverage>'
    '<ValueFormat1 value="4"/><ValueFormat2 value="0"/><PairSet index="0"><PairValueRecord index="0"><SecondGlyph value="%s"/><Value1 XAdvance="-77"/></PairValueRecord></PairSet></PairPos></Lookup>') % (idx, flag, a, b)
CASES['format-flag-ignorebase'] = ('PairPos with LookupFlag IgnoreBaseGlyphs: m1 m2 across a base glyph', gpos(pair(0, 'm1', 'm2', 2)), ['ก\u0e31ข\u0e34', 'ก\u0e31\u0e34'])
CASES['format-flag-ignorelig'] = ('PairPos with LookupFlag IgnoreLigatures: g1 g2 across a ligature glyph', gpos(pair(0, 'g1', 'g2', 4)), ['ก\u0e2fข', 'กข', 'ก\u0e2f\u0e2fข'])
# ---- required feature (ReqFeatureIndex) with an unregistered tag
CASES['format-required-feature'] = ('Required feature (ReqFeatureIndex) with tag zzzz', gpos(single(0, ['g3'], 'XAdvance="-5"') + single(1, ['g2'], 'XAdvance="123"'),
    '<LookupListIndex index="0" value="0"/>', '<LookupListIndex index="0" value="1"/>'), ['กขค', 'ข'])
for scr, tag, texts in (('deva', 'dev2', ['कखग', 'ख']), ('khmr', 'khmr', ['កខគ', 'ខ']), ('sinh', 'sinh', ['කඛග', 'ඛ'])):
    CASES['format-required-feature-' + scr] = ('Required feature (ReqFeatureIndex) with tag zzzz, script ' + tag, gpos(single(0, ['g3'], 'XAdvance="-5"') + single(1, ['g2'], 'XAdvance="123"'),
        '<LookupListIndex index="0" value="0"/>', '<LookupListIndex index="0" value="1"/>', tag), texts)


# ---- step 2 (reference-side coverage): behaviors HarfBuzz runs that no test reached
CASES['format-multiple-single'] = ('MultipleSubst with one-glyph and empty sequences (substitution and deletion) and a normal one', gsub(multiple(0, {'g1': ['g5'], 'g2': ['g6', 'g7'], 'g3': []})), ['กขค', 'ก\u0e31ข', 'คก', 'ค\u0e31'])
CASES['format-ligature-single'] = ('LigatureSubst with a one-component ligature beside a two-component one', gsub(ligature(0, [(['g1'], 'lig'), (['g2', 'g3'], 'g8')])), ['กขค', 'ก\u0e31', 'ขค\u0e31', 'ข\u0e31ค'])
CASES['format-context-length'] = ('ContextSubst calling lookups that change the length: multiple substitution, then a single substitution later in the context',
    gsub(context3(0, [['g1'], ['g2'], ['g3']], [(0, 1), (2, 2)]) + multiple(1, {'g1': ['g5', 'g6']}) + single_sub(2, {'g3': 'g7'})), ['กขค', 'กขคกขค', 'กข'])
CASES['format-context-ligature'] = ('ContextSubst calling a ligature lookup, then a lookup on a later position',
    gsub(context3(0, [['g1'], ['g2'], ['g3'], ['g4']], [(0, 1), (2, 2)]) + ligature(1, [(['g1', 'g2'], 'g8')]) + single_sub(2, {'g3': 'g7'})), ['กขคฆ', 'ก\u0e31ขคฆ', 'กขค'])
CASES['format-context-order'] = ('ContextSubst with lookup records out of order (later position first) and a deleting lookup',
    gsub(context3(0, [['g1'], ['g2'], ['g3']], [(2, 2), (0, 1)]) + multiple(1, {'g1': []}) + single_sub(2, {'g3': 'g7'})), ['กขค', 'กขคก'])
CASES['format-context-delete-first'] = ('ContextSubst whose first lookup record deletes the current glyph: HarfBuzz then takes the match positions after it as removed',
    gsub(context3(0, [['g1'], ['g2'], ['g3'], ['g4']], [(0, 1), (1, 2), (2, 3)]) + multiple(1, {'g1': []}) + single_sub(2, {'g2': 'g6'}) + single_sub(3, {'g3': 'g7'})), ['กขคฆ', 'กขคฆกขคฆ', 'ขกขคฆ'])
CASES['format-context-lig3'] = ('ContextSubst calling a three-glyph ligature, then lookups on positions inside and after it',
    gsub(context3(0, [['g1'], ['g2'], ['g3'], ['g4']], [(0, 1), (2, 2), (3, 3)]) + ligature(1, [(['g1', 'g2', 'g3'], 'g8')]) + single_sub(2, {'g3': 'g7'}) + single_sub(3, {'g4': 'g6'})), ['กขคฆ', 'กขคฆจ'])
CASES['format-context-seqindex'] = ('ContextSubst with a lookup record whose sequence index is beyond the input',
    gsub(context3(0, [['g1'], ['g2']], [(5, 1), (1, 2)]) + single_sub(1, {'g1': 'g5'}) + single_sub(2, {'g2': 'g6'})), ['กข'])
CASES['format-vowel-constraints'] = ('Prohibited vowel sequences (HarfBuzz vowel constraints) in Oriya, Telugu, Kannada, Malayalam, Sinhala, Gujarati: a dotted circle',
    gsub(single_sub(0, {'g8': 'g8'})), ['\u0b0f\u0b57', '\u0c3f\u0c55', '\u0c46\u0c55', '\u0c89\u0cbe', '\u0d07\u0d57', '\u0d8b\u0ddf', '\u0d8f\u0ddf', '\u0a85\u0abe\u0ac5'])
CASES['format-lao-ece'] = ('Lao U+0ECE (Unicode 15) is a mark: clusters with SARA AM', gsub(single_sub(0, {'g8': 'g8'})), ['\u0e81\u0ece\u0eb3', '\u0e81\u0ece\u0ecd\u0eb2'])
CASES['format-ignorable-nospace'] = ('Default-ignorable characters in a font without a space glyph are deleted and their clusters merged', gsub(single_sub(0, {'g8': 'g8'})),
    ['\ufeffกข', 'ก\u200bข', 'ก\u2060\u2060ข', 'กข\ufeff'])
CASES['format-all-simple'] = ('Text without marks is only decomposed (HarfBuzz all_simple): U+0934 stays as U+0933 U+093C', gsub(single_sub(0, {'g8': 'g8'})),
    ['\u0934', '\u0934क', 'क\u0934\u093c', '\u0934\u0915\u093f'])
KERN_DFLT = lambda script: gpos(single(0, ['g7'], 'XAdvance="-1"'), script=script)
CASES['format-default-deva'] = ('Devanagari font made for DFLT only: default shaper (no reordering)', gsub(single_sub(0, {'g1': 'g5'}), script='DFLT') + KERN_DFLT('DFLT'), ['कि', 'क्ष', 'र्क'])
CASES['format-default-mymr'] = ('Myanmar font made for mymr (before the specification): default shaper, clig applied', gsub(multiple(0, {'m1': ['g8', 'm1']}).replace('LookupType value="2"', 'LookupType value="2"'), script='mymr').replace('<FeatureTag value="ccmp"/>', '<FeatureTag value="clig"/>') + KERN_DFLT('mymr'),
    ['\u1030', '\u1000\u1030', '\u1031\u1000'])
def gsub_langsys(langs, script="thai"):
    # a script with a default LangSys (feature 0) and language systems [(tag, feature index)]; feature i substitutes g1 by g(5+i)
    feats = ''.join('<FeatureRecord index="%d"><FeatureTag value="ccmp"/><Feature><LookupListIndex index="0" value="%d"/></Feature></FeatureRecord>' % (i, i) for i in range(len(langs) + 1))
    lsr = ''.join('<LangSysRecord index="%d"><LangSysTag value="%s"/><LangSys><ReqFeatureIndex value="65535"/><FeatureIndex index="0" value="%d"/></LangSys></LangSysRecord>' % (i, t, fi) for i, (t, fi) in enumerate(langs))
    lookups = ''.join(single_sub(i, {'g1': 'g%d' % (5 + i)}) for i in range(len(langs) + 1))
    return ('<GSUB><Version value="0x00010000"/><ScriptList><ScriptRecord index="0"><ScriptTag value="' + script + '"/><Script><DefaultLangSys>'
            '<ReqFeatureIndex value="65535"/><FeatureIndex index="0" value="0"/></DefaultLangSys>' + lsr + '</Script></ScriptRecord></ScriptList><FeatureList>' + feats + '</FeatureList><LookupList>' + lookups + '</LookupList></GSUB>')
for lang in ('ml', 'th', 'mr', 'zz', 'pi', ''):
    CASES['format-langsys-' + (lang or 'none')] = ('Language system selection (HarfBuzz order: the language tags, then dflt, then the default LangSys); language ' + (lang or 'none'),
        gsub_langsys([('MLR ', 1), ('dflt', 2), ('PAL ', 3)]), ['กข'], ) if lang else ('Language system selection; no language: the dflt record', gsub_langsys([('MLR ', 1), ('dflt', 2), ('PAL ', 3)]), ['กข'])
LANG_OF = {'format-langsys-' + l: l for l in ('ml', 'th', 'mr', 'zz', 'pi')}
CASES['format-recursion'] = ('ContextSubst whose lookup record calls the same lookup (recursion limit)',
    gsub(context3(0, [['g1', 'g5'], ['g2']], [(0, 0), (0, 1)]) + single_sub(1, {'g1': 'g5'})), ['กข', 'กขกข'])
pair2 = lambda idx, fmt: (('<Lookup index="%d"><LookupType value="2"/><LookupFlag value="0"/><PairPos index="0" Format="1"><Coverage><Glyph value="g1"/><Glyph value="g2"/></Coverage>'
    '<ValueFormat1 value="4"/><ValueFormat2 value="5"/><PairSet index="0"><PairValueRecord index="0"><SecondGlyph value="g2"/><Value1 XAdvance="-20"/><Value2 XPlacement="15" XAdvance="7"/></PairValueRecord></PairSet>'
    '<PairSet index="1"><PairValueRecord index="0"><SecondGlyph value="g3"/><Value1 XAdvance="-30"/><Value2 XPlacement="5" XAdvance="3"/></PairValueRecord></PairSet></PairPos></Lookup>') % idx if fmt == 1 else
    ('<Lookup index="%d"><LookupType value="2"/><LookupFlag value="0"/><PairPos index="0" Format="2"><Coverage><Glyph value="g1"/><Glyph value="g2"/></Coverage>'
    '<ValueFormat1 value="4"/><ValueFormat2 value="5"/><ClassDef1><ClassDef glyph="g1" class="1"/><ClassDef glyph="g2" class="1"/></ClassDef1><ClassDef2><ClassDef glyph="g2" class="1"/><ClassDef glyph="g3" class="1"/></ClassDef2>'
    '<Class1Record index="0"><Class2Record index="0"><Value1 XAdvance="0"/><Value2 XPlacement="0" XAdvance="0"/></Class2Record><Class2Record index="1"><Value1 XAdvance="0"/><Value2 XPlacement="0" XAdvance="0"/></Class2Record></Class1Record>'
    '<Class1Record index="1"><Class2Record index="0"><Value1 XAdvance="0"/><Value2 XPlacement="0" XAdvance="0"/></Class2Record><Class2Record index="1"><Value1 XAdvance="-25"/><Value2 XPlacement="9" XAdvance="4"/></Class2Record></Class1Record>'
    '</PairPos></Lookup>') % idx)
CASES['format-pair-value2'] = ('PairPos format 1 with values for the second glyph (the pair then continues after it)', gpos(pair2(0, 1)), ['กขค', 'ขค', 'กขข', 'กข\u0e31ค'])
CASES['format-pair-value2-class'] = ('PairPos format 2 with values for the second glyph', gpos(pair2(0, 2)), ['กขค', 'ขขค', 'กข\u0e31ค'])
CASES['format-mark-nobase'] = ('MarkBasePos and MarkLigPos where no base or ligature precedes the mark', gpos(mark_base(0,
    '<BaseAnchor index="INDEX" Format="1"><XCoordinate value="250"/><YCoordinate value="700"/></BaseAnchor>', '<MarkAnchor Format="1"><XCoordinate value="100"/><YCoordinate value="550"/></MarkAnchor>')),
    ['\u0e31', '\u0e31\u0e31ก\u0e31', ' \u0e31', 'ก\u0e31\u0e31'])

def raw_cmap(subtables):
    """cmap table bytes from [(platform, encoding, format, {cp: gid})], subtables in the given order"""
    bodies = []
    for p, e, f, m in subtables:
        if f == 0:
            arr = bytes(m.get(c, 0) for c in range(256)); bodies.append(struct.pack('>HHH', 0, 6 + 256, 0) + arr)
        elif f == 6:
            first = min(m); last = max(m); arr = b''.join(struct.pack('>H', m.get(c, 0)) for c in range(first, last + 1))
            bodies.append(struct.pack('>HHHHH', 6, 10 + len(arr), 0, first, last - first + 1) + arr)
        elif f == 10:
            first = min(m); last = max(m); arr = b''.join(struct.pack('>H', m.get(c, 0)) for c in range(first, last + 1))
            bodies.append(struct.pack('>HHIIII', 10, 0, 20 + len(arr), 0, first, last - first + 1) + arr)
        elif f == 13:
            groups = [(0x0E01, 0x0E08, ORDER.index('g3')), (0x0E31, 0x0E31, ORDER.index('m1'))]
            bodies.append(struct.pack('>HHIII', 13, 0, 16 + 12 * len(groups), 0, len(groups)) + b''.join(struct.pack('>III', *g) for g in groups))
        elif f == 2:
            bodies.append(struct.pack('>HHH', 2, 6 + 512 + 8, 0) + b'\0' * 512 + struct.pack('>HHhH', 0, 256, 0, 2) + b'')
        else:
            from fontTools.ttLib.tables._c_m_a_p import CmapSubtable
            t = CmapSubtable.newSubtable(f); t.platformID, t.platEncID, t.language = p, e, 0; t.cmap = {c: ORDER[g] for c, g in m.items()}
            ft = TTFont(); ft.setGlyphOrder(ORDER); bodies.append(t.compile(ft))
    order = sorted(range(len(subtables)), key=lambda k: subtables[k][:2]); subtables = [subtables[k] for k in order]; bodies = [bodies[k] for k in order]   # sorted, as the spec requires
    head = struct.pack('>HH', 0, len(subtables)); off = 4 + 8 * len(subtables); recs = b''
    for (p, e, f, m), b in zip(subtables, bodies):
        recs += struct.pack('>HHI', p, e, off); off += len(b)
    return head + recs + b''.join(bodies)

gid = {c: ORDER.index(g) for c, g in CMAP.items()}
rev = lambda m: {c: (ORDER.index('g8') if g == ORDER.index('g1') else g) for c, g in m.items()}   # same map but g1 -> g8: tells which subtable was used
CMAPS = {
    'format-cmap0': ('cmap (3,1) format 0 (byte encoding; Thai via a one-byte font) beside a Macintosh (1,0) format 6 that is not used', [(1, 0, 6, rev(gid)), (3, 1, 0, {c - 0x0E00 + 0xA0: g for c, g in gid.items() if c - 0x0E00 + 0xA0 < 256})], ['\u00a1\u00a2\u00a3', 'กข']),
    'format-cmap6': ('cmap (0,3) format 6 (trimmed table)', [(0, 3, 6, gid)], ['กขค', 'ก\u0e31ข\u0e34']),
    'format-cmap10': ('cmap (3,10) format 10 (trimmed array, 32-bit)', [(3, 10, 10, gid)], ['กขค', 'ก\u0e31']),
    'format-cmap-symbol': ('cmap (3,0) symbol: U+F0xx, and U+00xx looked up at U+F0xx', [(3, 0, 4, {0xF000 + 0x41 + i: g for i, g in enumerate(gid.values())}), (3, 1, 4, rev(gid))], ['ABC', '\uf041\uf042', 'กข']),
    'format-cmap-order': ('cmap subtable order: (0,4) format 12 before (3,1) and (0,3)', [(0, 3, 4, rev(gid)), (3, 1, 4, rev(gid)), (0, 4, 12, gid)], ['กขค']),
    'format-cmap-order2': ('cmap subtable order: (3,1) before (0,3)', [(0, 3, 4, rev(gid)), (3, 1, 4, gid)], ['กขค']),
    'format-cmap-mac-only': ('cmap with only a Macintosh (1,0) subtable: no character is mapped', [(1, 0, 6, gid)], ['กข']),
    'format-cmap13': ('cmap (3,10) format 13 (many-to-one ranges, as in fallback fonts)', [(3, 10, 13, {}), (3, 1, 4, gid)], ['กขค', 'ก\u0e31']),
    'format-decompose-latin': ('Thai font with e and U+0301 but not U+00E9: a Thai run decomposes it (HarfBuzz short-circuit normalization)', [(3, 1, 4, {**gid, 0x65: ORDER.index('g5'), 0x301: ORDER.index('m1')})], ['ก\u00e9', 'กe\u00e9', 'ก\u00e9\u0e31', 'ก\u00e8']),
    'format-recompose-latin': ('Font with e, U+0301 and U+00E9: decomposed input is recomposed (Thai and Devanagari runs)', [(3, 1, 4, {**gid, 0x65: ORDER.index('g5'), 0x301: ORDER.index('m1'), 0xE9: ORDER.index('g6'), 0x323: ORDER.index('m2')})], ['กe\u0301', 'ก\u0e31e\u0301', 'กe\u0323\u0301', 'कe\u0301', 'कe\u0323\u0301', 'ก\u00e9']),
    'format-cmap-unicode0': ('cmap (0,0) only', [(0, 0, 4, gid)], ['กขค']),
    'format-cmap-unicode1': ('cmap (0,1) only', [(0, 1, 4, gid)], ['กขค']),
    'format-cmap-unicode2': ('cmap (0,2) beside (0,0): (0,2) is preferred', [(0, 0, 4, rev(gid)), (0, 2, 4, gid)], ['กขค']),
    'format-cmap2': ('cmap (3,1) in format 2 (not read by HarfBuzz): no character is mapped', [(3, 1, 2, {}), (0, 3, 4, gid)], ['กข']),
}

def save(name, font, note, texts):
    ext = '.otf' if 'CFF ' in font else '.ttf'
    path = os.path.join(OUT, 'fonts', name + ext); font.save(path)
    fx = {'script': name, 'font': 'fonts/' + name + ext, 'font_source': 'generated by tools/make-format-fonts.py (public domain test font)',
          'note': note, **({'language': globals().get('LANG_OF', {})[name]} if name in globals().get('LANG_OF', {}) else {}),
          'reference': '', 'upem': 1000, 'cases': [{'text': t, 'glyphs': []} for t in texts]}
    json.dump(fx, open(os.path.join(OUT, name + '.json'), 'w'), ensure_ascii=False, indent=1)

for name, (note, gposxml, texts) in CASES.items():
    f = base_font(); buf = io.StringIO('<?xml version="1.0"?><ttFont>' + GDEF + gposxml + '</ttFont>')   # GPOS or GSUB
    f.importXML(buf); save(name, f, note, texts)
f = base_font(cff=True); f.importXML(io.StringIO('<?xml version="1.0"?><ttFont>' + GDEF + gpos(mark_base(0, '<BaseAnchor index="INDEX" Format="1"><XCoordinate value="250"/><YCoordinate value="700"/></BaseAnchor>', '<MarkAnchor Format="1"><XCoordinate value="100"/><YCoordinate value="550"/></MarkAnchor>') + single(1, ['g2'], 'XAdvance="-40"'), '<LookupListIndex index="0" value="0"/><LookupListIndex index="1" value="1"/>') + '</ttFont>'))
save('format-cff', f, 'CFF outlines (OpenType with PostScript outlines)', ['ก\u0e31ข', 'ขค'])
f = base_font(); f.importXML(io.StringIO('<?xml version="1.0"?><ttFont>' + GDEF + gsub(single_sub(0, {'g1': 'g5'})) + '</ttFont>'))
save('format-no-hmtx', f, 'Font without hhea and hmtx: advances are half an em (HarfBuzz)', ['กขค', 'ก\u0e31'])
p = os.path.join(OUT, 'fonts', 'format-no-hmtx.ttf'); g = TTFont(io.BytesIO(open(p, 'rb').read()), recalcBBoxes=False, recalcTimestamp=False)
del g['hhea']; del g['hmtx']; g.save(p)   # tables not read are written back as they are
for name, (note, subs, texts) in CMAPS.items():
    from fontTools.ttLib.tables.DefaultTable import DefaultTable
    f = base_font(); t = DefaultTable('cmap'); t.data = raw_cmap(subs); f['cmap'] = t; save(name, f, note, texts)   # bytes exactly as written
print(len(CASES) + 1 + len(CMAPS), 'fonts written to', OUT)
