# Test fonts for fonts without GPOS

Made with fontTools for tests of the kern table, fallback mark positioning and Hebrew presentation forms: GPOS removed,
a format 0 kern table added (latn-kern, arab-kern), and the names changed to "OTS Test ...". They are modified versions of:

- latn-kern.ttf: DejaVu Sans Condensed (Bitstream Vera license with DejaVu changes)
- arab-kern.ttf: Noto Naskh Arabic (SIL OFL 1.1)
- hebr-nogpos.ttf: Noto Rashi Hebrew (SIL OFL 1.1)
- arab-fallback.ttf: DejaVu Sans Condensed (Bitstream Vera license with DejaVu changes), GSUB and GPOS removed (Arabic fallback shaping)
- syrc-dflt.ttf: Noto Sans Syriac (SIL OFL 1.1), GSUB script syrc retagged DFLT (default shaper right to left)
- hebr-gposdflt.ttf: Noto Rashi Hebrew (SIL OFL 1.1), GPOS script hebr retagged DFLT (Hebrew gpos_tag)
- cff-nogpos.otf: GFS Baskerville (SIL OFL 1.1)

Each keeps its original license (OFL 1.1: https://openfontlicense.org; Bitstream Vera: https://dejavu-fonts.github.io/License.html);
the modified fonts are distributed only as test data under those licenses and must not be renamed back.

lig-a.ttf, lig-b.ttf, lig-c.ttf: made from scratch with fontTools (boxes; no license restrictions): a ligature f+i with
a mark between its components, then a mark ligature (lookup flags none, IgnoreLigatures, IgnoreMarks), for match_input's
ligature-component conditions, which neither HarfBuzz's tests nor random text reach.

mac-only.ttf: latn-kern.ttf with only a MacRoman (1,0) cmap subtable (format 6); kern3.ttf: latn-kern.ttf with an
OpenType kern table of format 3 (written by hand), both for HarfBuzz 8.5's handling of these.
mac-multi.ttf: latn-kern.ttf with three Macintosh subtables (1,1), (1,3), (1,25) and no MacRoman: HarfBuzz 8.5 picks one by
a binary search for platform 1, any encoding.
latn-kern-mark.ttf: latn-kern.ttf with a GPOS of one 'mark' feature (no 'kern'), so the kern table applies after a lookup
with manual ZWJ (ZWJ is skipped there as in HarfBuzz's kern machine).
