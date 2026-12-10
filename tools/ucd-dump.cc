// Unicode properties as HarfBuzz itself has them (its built-in UCD tables): for tools/gen-ucd-data.php.
//   g++ -O1 -std=c++17 -I<harfbuzz>/src tools/ucd-dump.cc <harfbuzz>/src/harfbuzz.cc -o ucd-dump && ./ucd-dump > ucd.txt
// Lines: code point (hex), general category, canonical combining class, script tag, one-level canonical decomposition
// (hex a,b or -), whether HarfBuzz composes it back (1/0), and HarfBuzz's modified combining class.
#include "hb.hh"
#include "hb-unicode.hh"
#include <cstdio>
static const char *GC[] = {"Cc","Cf","Cn","Co","Cs","Ll","Lm","Lo","Lt","Lu","Mc","Me","Mn","Nd","Nl","No","Pc","Pd","Pe","Pf","Pi","Po","Ps","Sc","Sk","Sm","So","Zl","Zp","Zs"};
int main () {
  hb_unicode_funcs_t *uf = hb_unicode_funcs_get_default ();
  for (hb_codepoint_t u = 0; u <= 0x10FFFF; u++) {
    hb_codepoint_t a, b, ab; char tag[5]; hb_tag_to_string (hb_script_to_iso15924_tag (hb_unicode_script (uf, u)), tag); tag[4] = 0;
    unsigned gc = hb_unicode_general_category (uf, u), ccc = hb_unicode_combining_class (uf, u);
    bool dec = (u < 0xAC00 || u > 0xD7A3) && hb_unicode_decompose (uf, u, &a, &b);
    if (gc == HB_UNICODE_GENERAL_CATEGORY_UNASSIGNED && !dec) continue;
    if (dec) { bool comp = hb_unicode_compose (uf, a, b, &ab) && ab == u; printf ("%X %s %u %s %X,%X %d %u\n", u, GC[gc], ccc, tag, a, b, comp, uf->modified_combining_class (u)); }
    else printf ("%X %s %u %s - 0 %u\n", u, GC[gc], ccc, tag, uf->modified_combining_class (u));
  }
}
