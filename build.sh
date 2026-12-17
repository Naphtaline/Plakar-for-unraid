#!/usr/bin/env bash
# Builds the plugin's Slackware package and updates plakar.plg
#   ./build.sh            version = today's date (YYYY.MM.DD)
#   ./build.sh 2026.12.17a
set -euo pipefail
cd "$(dirname "$0")"

VERSION="${1:-$(date +%Y.%m.%d)}"
NAME=plakar
PKG="archive/${NAME}-${VERSION}-x86_64-1.txz"

STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

cp -a src/. "$STAGE/"
find "$STAGE" -type d -exec chmod 755 {} +
find "$STAGE" -type f -exec chmod 644 {} +
chmod 755 "$STAGE/usr/local/emhttp/plugins/plakar/scripts/"*

mkdir -p archive
tar --owner=0 --group=0 --sort=name -C "$STAGE" -cJf "$PKG" .
MD5="$(md5sum "$PKG" | cut -d' ' -f1)"

sed -i \
  -e "s|<!ENTITY version \+\"[^\"]*\">|<!ENTITY version       \"${VERSION}\">|" \
  -e "s|<!ENTITY md5 \+\"[^\"]*\">|<!ENTITY md5           \"${MD5}\">|" \
  plakar.plg

echo "Package: $PKG"
echo "MD5    : $MD5"
echo "plakar.plg updated (version ${VERSION}). Remember to add an entry to <CHANGES>."
