---
name: A result different from HarfBuzz
about: Glyphs, positions or clusters that differ from HarfBuzz 12.3.2, a crash or a PHP warning
---

**PHP**: `php -r 'echo PHP_VERSION, " ", PCRE_VERSION, " ", PHP_INT_SIZE * 8, "-bit\n";'` gives:

**opentype-shaper version**:

**Font**: name and version, or a link to the file (a subset with the characters of the text is enough)

**Text** as code points (e.g. U+0915 U+094D U+0937):

**Options** given to `shape()` (`language`, `bot`):

**Result of opentype-shaper** (`$shaper->shape(...)['glyphs']`):

**Result of HarfBuzz**, if you can: `hb-shape --show-flags --cluster-level=0 font.ttf "text"`, or
`php tools/selfcheck.php font.ttf --texts=file.txt` in a git checkout of this repository

Security issues (crashes from crafted fonts, unbounded memory or time): please report them privately instead, see SECURITY.md.
