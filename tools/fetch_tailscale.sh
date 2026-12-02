#!/bin/bash
# Download the pinned Tailscale static build and verify it.
set -euo pipefail
cd "$(dirname "$0")/.."
VERSION=1.102.2
SHA256=ad2cde12f8de95f7b93a1e0401e652291c603d42b9d60a33fb1741eb38ab04d8
TGZ="vendor/tailscale_${VERSION}_amd64.tgz"
if [ ! -f "$TGZ" ]; then
  echo "downloading tailscale ${VERSION}…"
  curl -fsSL -o "$TGZ" "https://pkgs.tailscale.com/stable/tailscale_${VERSION}_amd64.tgz"
fi
echo "${SHA256}  ${TGZ}" | sha256sum -c -
rm -rf vendor/ts
mkdir -p vendor/ts
tar -xzf "$TGZ" -C vendor/ts
ls -lh "vendor/ts/tailscale_${VERSION}_amd64/"
