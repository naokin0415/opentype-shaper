#include "hb.hh"
#include "hb-unicode-emoji-table.hh"
#include <cstdio>
// HarfBuzz's Extended_Pictographic as ranges, for data/ExtendedPictographic.php (tools/gen-emoji-data.php)
int main () {
  long start = -1;
  for (unsigned u = 0; u <= 0x110000; u++) {
    bool e = u <= 0x10FFFF && _hb_emoji_is_Extended_Pictographic (u);
    if (e && start < 0) start = u;
    if (!e && start >= 0) { printf ("%lX %X\n", start, u - 1); start = -1; }
  }
}
