#!/bin/sh
# Makes a gzipped copy (model.glb.gz) next to every 3D model, so the server can send it as-is
# (see "3D models" in .htaccess). Run it again after adding or replacing a .glb.
cd "$(dirname "$0")/../assets/models/showroom" || exit 1
for f in *.glb; do
    if [ ! -f "$f.gz" ] || [ "$f" -nt "$f.gz" ]; then
        gzip -9 -n -k -f "$f" && echo "compressed $f: $(wc -c < "$f") -> $(wc -c < "$f.gz") bytes"
    fi
done
