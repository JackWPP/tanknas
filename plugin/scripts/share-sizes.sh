#!/bin/bash
# Compute per-share disk usage and cache it for the UI.
# Runs nightly from cron; can also be triggered from the console (shares.refresh job).
set -u
FLASH=/boot/config/plugins/tanknas
OUT_TMP=/var/tmp/tanknas/share-sizes.json
OUT_FLASH=$FLASH/cache/share-sizes.json
mkdir -p /var/tmp/tanknas "$FLASH/cache"
START=$(date +%s)
LINES=$(mktemp)
trap 'rm -f "$LINES"' EXIT

# Parse share names out of Unraid's state file (["name"] lines).
mapfile -t SHARES < <(grep -oP '^\["\K[^"]+' /var/local/emhttp/shares.ini 2>/dev/null)
for s in "${SHARES[@]}"; do
  p="/mnt/user/$s"
  [ -e "$p" ] || continue
  sz=$(du -sx --block-size=1 "$p" 2>/dev/null | awk '{print $1}')
  [ -n "${sz:-}" ] || sz=0
  printf '%s\t%s\n' "$s" "$sz" >> "$LINES"
done

TS=$(date +%s)
DUR=$((TS - START))
jq -Rn --argjson ts "$TS" --argjson dur "$DUR" \
  '[inputs | split("\t") | {(.[0]): (.[1] | tonumber)}] | add as $s | {ts:$ts, duration:$dur, sizes:($s // {})}' \
  < "$LINES" > "$OUT_TMP" 2>/dev/null || echo '{"ts":0,"sizes":{}}' > "$OUT_TMP"

cp -f "$OUT_TMP" "$OUT_FLASH" 2>/dev/null
echo "$(date '+%F %T') share sizes computed in ${DUR}s: $(wc -l < "$LINES") shares" >> /var/log/tanknas/share-sizes.log
