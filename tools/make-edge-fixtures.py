#!/usr/bin/env python3
"""Test fixtures for behaviors HarfBuzz runs that the test corpus did not reach, made from real
fonts of the corpus (tools/fonts.tsv; fetch them with tools/fetch-fonts.php) subset to the characters of the test texts.
    python3 tools/make-edge-fixtures.py <font directory> [name...]  ->  tests/fixtures/edge-*.json and fonts/edge-*.ttf
(names: only these fixtures)
Then `php tools/make-fixtures.php edge-...` records HarfBuzz's results. Fonts: SIL Open Font License (see tests/fixtures/fonts/OFL.txt)."""
import json, os, sys
from fontTools import subset
from fontTools.ttLib import TTFont

SRC = sys.argv[1]
OUT = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'tests', 'fixtures')
COMMON = [0x20, 0x25CC, 0x200B, 0x200C, 0x200D, 0x2010, 0x00A0, 0x034F, 0x00AD, 0x2060, 0xFE00, 0xFE01]
R = lambda a, b: list(range(a, b + 1))
CASES = [
    # name, font, unicodes kept (besides COMMON and the texts'), unicodes removed, note, texts
    # beginning of text (HB_BUFFER_FLAG_BOT, option 'bot'): marks at the start are drawn on a dotted circle
    ('edge-bot-thai', 'NotoSansThai-Regular.ttf', R(0x0E00, 0x0E7F), [], 'Beginning of text: Thai marks at the start', ['ั', 'ัก', '่ก', 'ิ่', 'กั', '๎'], True),
    ('edge-bot-lao', 'NotoSansLao-Regular.ttf', R(0x0E80, 0x0EFF), [], 'Beginning of text: Lao marks at the start', ['ັ', 'ັກ', 'ີ້', 'ກັ'], True),
    ('edge-bot-deva', 'NotoSansDevanagari-Regular.ttf', R(0x0900, 0x097F), [], 'Beginning of text: Devanagari marks at the start', ['ि', 'िक', 'ं', '्क', 'क', '़'], True),
    ('edge-bot-khmr', 'NotoSansKhmer-Regular.ttf', R(0x1780, 0x17FF), [], 'Beginning of text: Khmer marks at the start', ['ិ', 'ិក', '្ក', 'ក'], True),
    ('edge-bot-mymr', 'NotoSansMyanmar-Regular.ttf', R(0x1000, 0x109F), [], 'Beginning of text: Myanmar marks at the start', ['ိ', 'ိက', 'ျ', 'က'], True),
    ('edge-bot-sinh', 'NotoSansSinhala-Regular.ttf', R(0x0D80, 0x0DFF), [], 'Beginning of text: Sinhala marks at the start', ['ි', '්ක', 'ක'], True),
    ('edge-bot-tibt', 'NotoSerifTibetan-Regular.ttf', R(0x0F40, 0x0FBC), [], 'Beginning of text: Tibetan marks at the start', ['ི', 'ྐ', 'ཀ'], True),
    # language systems (option 'language'): forms that differ by language
    ('edge-lang-mar', 'NotoSansDevanagari-Regular.ttf', R(0x0900, 0x097F), [], 'Marathi (language mr: LangSys MAR)', ['झ', 'ल', 'श्र', 'र्\u200dय', 'ळ', 'शिक्षण', 'महाराष्ट्र', 'झाले', 'ल्ल'], {'language': 'mr'}),
    ('edge-lang-nep', 'NotoSansDevanagari-Regular.ttf', R(0x0900, 0x097F), [], 'Nepali (language ne: LangSys NEP)', ['झ', 'छ', 'नेपाल', 'भ', '५', '८', '९', 'झ्'], {'language': 'ne'}),
    ('edge-lang-san', 'NotoSansDevanagari-Regular.ttf', R(0x0900, 0x097F), [], 'Sanskrit (language sa: LangSys SAN)', ['क्ष्म्य', 'ह्म', 'श्च', 'द्ध', 'द्व', 'ङ्क्ष्व', 'ह्न'], {'language': 'sa'}),
    ('edge-lang-sat', 'NotoSansDevanagari-Regular.ttf', R(0x0900, 0x097F), [], 'Santali in Devanagari (language sat: LangSys SAT)', ['ञ', 'ण', 'ङ', 'ह़'], {'language': 'sat'}),
    ('edge-lang-mal', 'NotoSansMalayalam-Regular.ttf', R(0x0D00, 0x0D7F), [], 'Malayalam (language ml: LangSys MAL, then MLR)', ['ക്ത', 'ന്റ', 'ര്\u200d', 'ക്ക', 'സ്ത്ര', 'ത്മ'], {'language': 'ml'}),
    ('edge-lang-ksw', 'NotoSansMyanmar-Regular.ttf', R(0x1000, 0x109F), [], "S'gaw Karen (language ksw: LangSys KSW)", ['ၡ', 'ၥ', 'ၦ', 'ကၢ', 'ၡၢ်', 'ၦၤ'], {'language': 'ksw'}),
    ('edge-lang-mon', 'NotoSansMyanmar-Regular.ttf', R(0x1000, 0x109F), [], 'Mon (language mnw: LangSys MON)', ['ၚ', 'ၛ', 'ၞ', 'ၟ', 'ၠ', 'ဍ္ဍ', 'ညိ'], {'language': 'mnw'}),
    ('edge-lang-shn', 'NotoSansMyanmar-Regular.ttf', R(0x1000, 0x109F), [], 'Shan (language shn: LangSys SHN)', ['ၵ', 'ၶ', 'ၷ', 'ႁ', 'ၵႂ်', 'ႈ'], {'language': 'shn'}),
    ('edge-lang-pal-thai', 'NotoSansThaiLooped-Regular.ttf', R(0x0E00, 0x0E7F), [], 'Pali in Thai script (language pi: LangSys PAL)', ['ญ', 'ฐ', 'ญฺ', 'ฐุ', 'ญู', 'พุทฺธ'], {'language': 'pi'}),
    ('edge-lang-tam', 'taml-MuktaMalar.ttf', R(0x0B80, 0x0BFF), [], 'Tamil (language ta: LangSys TAM)', ['ஸ்ரீ', 'க்ஷ', 'ஶ்ரீ', 'தமிழ்'], {'language': 'ta'}),
    ('edge-vedic', 'NotoSansDevanagari-Regular.ttf', R(0x0900, 0x097F) + R(0x1CD0, 0x1CFF) + R(0xA8E0, 0xA8FF), [],
     'Devanagari with Vedic extensions (U+1CD0..U+1CFF, U+A8E0..U+A8FF)',
     ['क᳐', 'अ᳚', 'ॐ᳡', 'क्ष᳭', 'ग᳢᳣', 'स्व᳘ि', 'रा᳕', '᳐', 'कꣳ', 'ꣲ', 'क᳒ं', 'ह्मे᳡ं', 'ᳶᳵ', 'क᳷']),
    ('edge-emoji-thai', 'NotoSansThai-Regular.ttf', R(0x0E00, 0x0E7F), [],
     'Thai with emoji ZWJ sequences, modifiers, regional indicators, tag sequences, keycaps (clusters; emoji glyphs are missing)',
     ['สวัสดี👨‍👩‍👧', 'ไทย🇹🇭🇯🇵', '🏴\U000E0067\U000E0062\U000E0073\U000E0063\U000E0074\U000E007F ก', '👍🏽ก', 'ก\u200d👍', '1\ufe0f\u20e3ก', 'ก❤️ข', '🇹🇭🇹', 'ก👩🏽‍💻ข']),
    ('edge-emoji-deva', 'NotoSansDevanagari-Regular.ttf', R(0x0900, 0x097F), [],
     'Devanagari with emoji sequences (clusters)', ['नमस्ते🙏🏽', 'क्ष👨‍👩‍👧र', 'भारत🇮🇳', 'कि\u200d😀']),
    ('edge-decompose-deva', 'NotoSansDevanagari-Regular.ttf', R(0x0900, 0x097F), R(0x0958, 0x095F),
     'Devanagari font without the precomposed nukta letters U+0958..U+095F: they are decomposed',
     ['क़', 'ख़ग़', 'ज़्य', 'ड़ि', 'ढ़ी', 'फ़ॅ', 'य़ा', 'क़्ष']),
    ('edge-decompose-beng', 'NotoSansBengali-Regular.ttf', R(0x0980, 0x09FF), [0x09DC, 0x09DD, 0x09DF],
     'Bengali font without U+09DC, U+09DD, U+09DF: they are decomposed', ['ড়', 'ঢ়ি', 'য়া', 'ড়্য']),
    ('edge-nbhyphen-thai', 'NotoSansThai-Regular.ttf', R(0x0E00, 0x0E7F), [0x2011],
     'Thai font with U+2010 but not U+2011 (non-breaking hyphen drawn with the hyphen)', ['ก‑ข', '‑', 'ก‐ข‑ค']),
    ('edge-dotreph-mlym', 'NotoSansMalayalam-Regular.ttf', R(0x0D00, 0x0D7F), [],
     'Malayalam dot reph (U+0D4E) at the start of broken clusters', ['ൎ', 'ൎി', 'ൎക', 'കൎ്', 'ൎൎ', 'ൎ\u200dി']),
    ('edge-use-sinhala', 'NotoSansSinhala-Regular.ttf', R(0x0D80, 0x0DFF), [],
     'Sinhala clusters ending with virama and ZWNJ or ZWJ (Universal Shaping Engine)', ['ක්\u200c', 'ක්\u200cෂ', 'ක්\u200dෂ', 'ශ්\u200dර', 'ක්\u200c\u200d']),
    ('edge-use-tibetan', 'NotoSerifTibetan-Regular.ttf', R(0x0F00, 0x0FFF), [],
     'Tibetan numeral clusters with marks (Universal Shaping Engine)', ['༡༘', '༢༹', '༣༵', '༤༷', '༠༡༢༘', 'ཀ༡༘']),
    # a font whose GSUB has only DFLT (HarfBuzz's default shaper) and whose GPOS has the script's own tag: each table
    # chooses its script on its own (Noto Sans Elymaic 1.002: GPOS 'dist' under 'elym')
    ('edge-gpos-script-elym', 'NotoSansElymaic-Regular.ttf', R(0x10FE0, 0x10FF6), [],
     "GSUB with only DFLT, GPOS with the script's tag (elym): the GPOS script chosen on its own (right to left)",
     ['𐿭𐿩', '𐿦𐿭𐿤', '𐿳𐿡𐿠𐿭𐿩', '𐿮𐿩𐿡', '𐿥𐿠𐿵𐿩', '𐿱𐿫𐿬𐿠 𐿦𐿭𐿤 𐿶 𐿥𐿳𐿥𐿣']),
]
for name, font, keep, drop, note, texts, *extra in CASES:
    if sys.argv[2:] and name not in sys.argv[2:]:
        continue
    src = os.path.join(SRC, font)
    cps = set(keep) | set(COMMON) | {ord(c) for t in texts for c in t}
    have = set(TTFont(src, lazy=True).getBestCmap())
    cps = sorted((cps & have) - set(drop))
    opt = subset.Options(); opt.layout_features = ['*']; opt.layout_scripts = ['*']; opt.glyph_names = True; opt.notdef_outline = True
    opt.name_IDs = ['*']; opt.name_languages = ['*']; opt.hinting = False; opt.drop_tables += ['DSIG']
    f = TTFont(src); s = subset.Subsetter(opt); s.populate(unicodes=cps); s.subset(f)
    path = os.path.join(OUT, 'fonts', name + '.ttf'); f.save(path)
    fx = {'script': name, 'font': 'fonts/' + name + '.ttf', 'font_source': font.replace('.ttf', '') + ' (subset with fontTools, SIL Open Font License)',
          'note': note, **({'bot': True} if extra and extra[0] is True else {}), **(extra[0] if extra and isinstance(extra[0], dict) else {}), 'reference': '', 'upem': f['head'].unitsPerEm, 'cases': [{'text': t, 'glyphs': []} for t in texts]}
    json.dump(fx, open(os.path.join(OUT, name + '.json'), 'w'), ensure_ascii=False, indent=1)
    print(f'{name}: {len(cps)} characters, {os.path.getsize(path)} bytes')
