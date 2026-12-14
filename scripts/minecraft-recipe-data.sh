#!/usr/bin/env bash
#
# Generate vanilla Minecraft recipe data for `php artisan recipes:import`.
#
# Run this on a machine with Java (not needed on the web server):
#   scripts/minecraft-recipe-data.sh 26.4
#
# Output: storage/app/minecraft/<version>/ with only the files the importer reads.
# Mojang's EULA forbids redistributing the game files, so everything is written
# under storage/app, which git ignores. Keep it that way.
#
# To update a server, copy the output folder there, then import it:
#   rsync -a storage/app/minecraft/26.4/ user@server:/path/to/app/storage/app/minecraft/26.4/
#   php artisan recipes:import storage/app/minecraft/26.4 --mc-version=26.4

set -euo pipefail

VERSION="${1:?Usage: $0 <minecraft version, e.g. 26.4>}"
if [[ ! "$VERSION" =~ ^[A-Za-z0-9._-]+$ || "$VERSION" == .* ]]; then
  echo "Invalid version: $VERSION" >&2
  exit 1
fi

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$ROOT/storage/app/minecraft/$VERSION"
WORK="$ROOT/storage/app/minecraft/work-$VERSION"
MANIFEST_URL="https://piston-meta.mojang.com/mc/game/version_manifest_v2.json"

for tool in java curl python3 unzip shasum; do
  command -v "$tool" >/dev/null || { echo "Missing required tool: $tool" >&2; exit 1; }
done

mkdir -p "$WORK"
cd "$WORK"

curl -fsSL "$MANIFEST_URL" -o manifest.json
VERSION_URL="$(python3 -I -c '
import json, sys
found = [v["url"] for v in json.load(open("manifest.json"))["versions"] if v["id"] == sys.argv[1]]
sys.exit("Version not found: " + sys.argv[1]) if not found else print(found[0])
' "$VERSION")"
curl -fsSL "$VERSION_URL" -o version.json

read -r JAVA_NEEDED SERVER_URL SERVER_SHA CLIENT_URL CLIENT_SHA <<<"$(python3 -I -c '
import json
v = json.load(open("version.json")); d = v["downloads"]
print(v["javaVersion"]["majorVersion"], d["server"]["url"], d["server"]["sha1"], d["client"]["url"], d["client"]["sha1"])
')"

JAVA_HAVE="$(java -version 2>&1 | sed -n 's/.*version "\([0-9]*\).*/\1/p' | head -1)"
if [[ -z "$JAVA_HAVE" || "$JAVA_HAVE" -lt "$JAVA_NEEDED" ]]; then
  echo "Minecraft $VERSION needs Java $JAVA_NEEDED or newer (found: ${JAVA_HAVE:-none})." >&2
  exit 1
fi

fetch() { # url sha1 file
  if [[ ! -f "$3" ]] || ! echo "$2  $3" | shasum -a 1 -c - >/dev/null 2>&1; then
    echo "Downloading $3..."
    curl -fsSL "$1" -o "$3"
  fi
  echo "$2  $3" | shasum -a 1 -c -
}
fetch "$SERVER_URL" "$SERVER_SHA" server.jar
fetch "$CLIENT_URL" "$CLIENT_SHA" client.jar

echo "Running the data generator..."
rm -rf generated
java -DbundlerMainClass=net.minecraft.data.Main -jar server.jar --server --reports >generator.log 2>&1 \
  || { tail -40 generator.log >&2; exit 1; }

# Older versions use plural folder names (recipes, tags/items).
DATA=generated/data/minecraft
RECIPES="$DATA/recipe"; [[ -d "$RECIPES" ]] || RECIPES="$DATA/recipes"
TAGS="$DATA/tags/item"; [[ -d "$TAGS" ]] || TAGS="$DATA/tags/items"

rm -rf "$OUT"
mkdir -p "$OUT/data/minecraft/tags" "$OUT/reports" "$OUT/assets/minecraft/lang"
cp -R "$RECIPES" "$OUT/data/minecraft/recipe"
cp -R "$TAGS" "$OUT/data/minecraft/tags/item"
cp generated/reports/registries.json "$OUT/reports/"
unzip -p client.jar assets/minecraft/lang/en_us.json >"$OUT/assets/minecraft/lang/en_us.json"

echo "Ready: $OUT ($(find "$OUT/data/minecraft/recipe" -name '*.json' | wc -l | tr -d ' ') recipe files)"
