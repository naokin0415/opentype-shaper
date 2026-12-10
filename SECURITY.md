# Security policy

opentype-shaper reads font files and text that may come from users (uploaded fonts, form data). A font or a text that
makes it crash with anything else than a `RuntimeException`, emit a PHP warning, write outside its buffers (in
HarfBuzz compiled to PHP), use memory or time without bound, or read outside the font data, is a security issue.

Report it privately through GitHub's private vulnerability reporting (the repository's *Security* tab, *Report a
vulnerability*), not in a public issue. Give the PHP version, the font (or how it was made) and the text as code
points. We answer within two weeks; fixes go into the latest minor version.

Supported: the latest minor version of 1.x.
