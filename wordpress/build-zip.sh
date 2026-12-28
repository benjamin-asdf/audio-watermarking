#!/usr/bin/env bash
## Builds the installable plugin: wordpress/build/earmark-store-<version>.zip
## (WordPress > Plugins > Add plugin > Upload). Refuses a version mismatch between the files.
set -euo pipefail
cd "$(dirname "$0")"
version=$(sed -n 's/^ \* Version: *//p' earmark-store/earmark-store.php)
grep -qx "Stable tag: $version" earmark-store/readme.txt || { echo "readme.txt has another version than $version" >&2; exit 1; }
grep -q "'EARMARK_STORE_VERSION', '$version'" earmark-store/earmark-store.php || { echo "EARMARK_STORE_VERSION is not $version" >&2; exit 1; }
mkdir -p build
zip="$PWD/build/earmark-store-$version.zip"
rm -f "${zip:?}"
python3 -I - "$zip" <<'PY'
import pathlib, sys, zipfile
with zipfile.ZipFile(sys.argv[1], "w", zipfile.ZIP_DEFLATED) as z:
    for f in sorted(pathlib.Path("earmark-store").rglob("*")):
        if f.is_file() and not any(p.startswith(".") for p in f.parts):
            z.write(f)
PY
echo "$zip"
