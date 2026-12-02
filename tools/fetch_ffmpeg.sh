#!/bin/bash
# Download the pinned static ffmpeg build used for video posters.
# The tar is stored on flash; start.sh extracts only the ffmpeg binary to
# /usr/local/sbin because /boot is mounted with fmask=0177 (not executable).
set -euo pipefail
cd "$(dirname "$0")/.."
DEST=plugin/bin/ffmpeg.tar.xz
URL=https://johnvansickle.com/ffmpeg/releases/ffmpeg-release-amd64-static.tar.xz
SHA=abda8d77ce8309141f83ab8edf0596834087c52467f6badf376a6a2a4c87cf67
mkdir -p plugin/bin
if [ ! -s "$DEST" ]; then
  curl -L --fail --retry 3 -o "$DEST.part" "$URL"
  mv "$DEST.part" "$DEST"
fi
echo "$SHA  $DEST" | sha256sum -c -
echo "OK: $DEST ($(stat -c%s "$DEST") bytes)"
