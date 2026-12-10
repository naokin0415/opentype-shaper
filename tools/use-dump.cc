#include "hb.hh"
#include "hb-ot-shaper-use-machine.hh"
#include "hb-ot-shaper-use-table.hh"
#include <cstdio>
// every code point's USE category (number), for tools/make-use-data.py
int main () { for (unsigned u = 0; u <= 0x10FFFF; u++) { unsigned c = hb_use_get_category (u); if (c) printf ("%X %u\n", u, c); } }
