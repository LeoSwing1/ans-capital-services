#!/usr/bin/env bash
# Pull the two webfonts onto your own domain.
#
# Why bother: served from Google, the browser has to resolve and handshake
# with fonts.googleapis.com, read the CSS it returns, then resolve and
# handshake with fonts.gstatic.com before the first byte of a font arrives.
# That chain is what pushed Largest Contentful Paint past four seconds on a
# phone. Served from your own domain the files come down the connection that
# is already open, and you can go back to display=swap so the real face
# always shows, even on a slow first visit.
#
# Run once, from the site root:  bash tools/self-host-fonts.sh
# Then follow the two edits it prints at the end.

set -euo pipefail
OUT="assets/fonts"
CSS="assets/css/fonts.css"
UA="Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36"
URL="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&family=Inter:wght@400;500;600;700&display=swap"

mkdir -p "$OUT"
echo "Fetching the font stylesheet…"
curl -sS -A "$UA" "$URL" -o /tmp/gf.css

echo "/* Self-hosted. Regenerate with tools/self-host-fonts.sh */" > "$CSS"
python3 - "$OUT" "$CSS" <<'PY'
import re, sys, os, urllib.request
out, css_path = sys.argv[1], sys.argv[2]
css = open("/tmp/gf.css", encoding="utf-8").read()
seen = {}
def grab(m):
    url = m.group(1)
    name = os.path.basename(url.split("?")[0])
    if name not in seen:
        urllib.request.urlretrieve(url, os.path.join(out, name))
        seen[name] = True
        print("  ", name)
    return "url(../fonts/%s)" % name
css = re.sub(r"url\((https://fonts\.gstatic\.com/[^)]+)\)", grab, css)
open(css_path, "a", encoding="utf-8").write(css)
print(f"\n{len(seen)} files in {out}")
PY

cat <<'TXT'

Two edits left, both in gen_core.py:

1. Replace the three fonts.googleapis.com <link> tags (and the preconnects
   above them) with one line:

       <link rel="stylesheet" href="assets/css/fonts.css">

2. Preload the two faces the first screen needs, just above it — use the real
   filenames printed above:

       <link rel="preload" as="font" type="font/woff2" crossorigin
             href="assets/fonts/<the Outfit 600 file>.woff2">
       <link rel="preload" as="font" type="font/woff2" crossorigin
             href="assets/fonts/<the Inter 400 file>.woff2">

Then: python3 build.py

The fallback faces in style.css can stay — they cost nothing and still cover
the moment before the font arrives.
TXT
