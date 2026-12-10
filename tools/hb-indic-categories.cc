#include "hb.hh"
#include "hb-ot-shaper-indic.hh"
#include <cstdio>
// HarfBuzz's Indic table (also used for Khmer and Myanmar) for every code point up to U+1FFFF: code point, category,
// position; tools/gen-indic-data.php keeps the ranges the table lists (hb-ot-shaper-indic-table.cc)
int main () { for (unsigned u = 0; u <= 0x1FFFF; u++) { uint16_t v = hb_indic_get_categories (u); printf ("%04X %u %u\n", u, v & 0xFF, v >> 8); } }
