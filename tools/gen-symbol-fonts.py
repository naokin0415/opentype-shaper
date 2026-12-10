# Writes the symbol-cmap test fonts: python3 tools/gen-symbol-fonts.py tests/fixtures <PUA code point of U+0627 for page 0xB200>
# (php -r 'echo (require "data/ArabicPua.php")["simp"][0x627];'). Requires fontTools.
import sys
from fontTools.fontBuilder import FontBuilder
from fontTools.pens.ttGlyphPen import TTGlyphPen
from fontTools.ttLib.tables._c_m_a_p import cmap_format_4
def box(w):
    p=TTGlyphPen(None); p.moveTo((50,0)); p.lineTo((50,500)); p.lineTo((w-50,500)); p.lineTo((w-50,0)); p.closePath(); return p.glyph()
def build(path, page, mapping):
    names=['.notdef','g1','g2']
    fb=FontBuilder(1000,isTTF=True); fb.setupGlyphOrder(names)
    fb.setupCharacterMap({})
    st=cmap_format_4(4); st.platformID=3; st.platEncID=0; st.language=0; st.cmap={k:v for k,v in mapping.items()}
    fb.setupGlyf({n:box(600+100*i) for i,n in enumerate(names)})
    fb.setupHorizontalMetrics({n:(600+100*i,50) for i,n in enumerate(names)})
    fb.setupHorizontalHeader(ascent=800,descent=-200)
    fb.setupNameTable({'familyName':'OtsSymbolTest','styleName':'Regular'})
    fb.setupOS2(version=0, fsSelection=page|0x40)
    fb.setupPost()
    fb.font['cmap'].tables=[st]
    fb.save(path)
build(sys.argv[1]+'/symbol-page0.ttf', 0, {0xF041:'g1'})
build(sys.argv[1]+'/symbol-pageB200.ttf', 0xB200, {int(sys.argv[2]):'g2'})
