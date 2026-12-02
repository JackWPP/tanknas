#!/bin/bash
# TankNAS runtime bootstrap: called by the .plg install step and by hand.
set -u
FLASH=/boot/config/plugins/tanknas
mkdir -p /var/log/tanknas /var/run/tailscale
mkdir -p /var/tmp/tanknas/jobs /var/tmp/tanknas/thumbs /var/tmp/tanknas/zips /var/tmp/tanknas/uploads /var/tmp/tanknas/logs

# Restore root SSH authorized_keys from flash. Unraid /root is tmpfs and rc.sshd
# does not restore root keys, so an installed pubkey would be lost on reboot.
if [ -f "$FLASH/ssh/authorized_keys" ]; then
  install -d -m700 /root/.ssh
  install -m600 "$FLASH/ssh/authorized_keys" /root/.ssh/authorized_keys
fi

# Static ffmpeg is stored on flash, but /boot is mounted with fmask=0177 and
# cannot execute binaries directly. Extract/copy it to /usr/local/sbin.
if [ -s "$FLASH/bin/ffmpeg.tar.xz" ] && [ ! -x /usr/local/sbin/ffmpeg ]; then
  TMPFF=$(mktemp -d 2>/dev/null || echo /tmp/tanknas-ffmpeg)
  mkdir -p "$TMPFF" /usr/local/sbin
  if tar -xJf "$FLASH/bin/ffmpeg.tar.xz" -C "$TMPFF" >/dev/null 2>&1; then
    FFBIN=$(find "$TMPFF" -type f -name ffmpeg | head -1)
    if [ -n "${FFBIN:-}" ]; then
      cp "$FFBIN" /usr/local/sbin/ffmpeg && chmod 755 /usr/local/sbin/ffmpeg
      logger -t tanknas "static ffmpeg installed: $(/usr/local/sbin/ffmpeg -version 2>/dev/null | head -1)"
    fi
  fi
  rm -rf "$TMPFF"
fi

# DNS guard first: tailscaled and plugin updates need a working resolver.
/bin/bash "$FLASH/scripts/guard.sh" >>/var/log/tanknas/install.log 2>&1

# Keep mover enabled: write-cache shares rely on the nightly cache->array sweep.
# shareMoverActive lives only in runtime var.ini (reset on reboot), re-assert here.
if grep -q 'shareMoverActive="no"' /var/local/emhttp/var.ini 2>/dev/null; then
  sed -i 's/^shareMoverActive="no"/shareMoverActive="yes"/' /var/local/emhttp/var.ini
fi

# The RTC on this box can be hours off. DNS is fixed above, so step the clock
# once with NTP before ntpd settles (ntpd -g would also do it, but only after DNS).
if command -v ntpdate >/dev/null 2>&1 && command -v /etc/rc.d/rc.ntpd >/dev/null 2>&1; then
  /etc/rc.d/rc.ntpd stop >/dev/null 2>&1 || true
  OFFSET=$(ntpdate -q ntp1.aliyun.com 2>/dev/null | sed -n 's/.*offset \([-0-9.]*\).*/\1/p' | head -1)
  if [ -n "${OFFSET:-}" ]; then
    NEED=$(awk -v o="$OFFSET" 'BEGIN{o=o<0?-o:o; print (o>5)?1:0}')
    if [ "$NEED" = "1" ]; then
      ntpdate -u ntp1.aliyun.com >>/var/log/tanknas/install.log 2>&1 || true
      logger -t tanknas "clock stepped (offset ${OFFSET}s)"
      echo "$(date '+%F %T') clock stepped (offset ${OFFSET}s)" >>/var/log/tanknas/install.log
    fi
  fi
  /etc/rc.d/rc.ntpd start >>/var/log/tanknas/install.log 2>&1 || true
fi

# Register cron entries (plugin cron files are merged by update_cron).
if [ -f "$FLASH/tanknas.cron" ]; then
  /usr/local/sbin/update_cron >>/var/log/tanknas/install.log 2>&1
  # at boot this runs before plugin install creates the /var/log/plugins symlink
  ( sleep 12; [ -L /var/log/plugins/tanknas.plg ] && /usr/local/sbin/update_cron >/dev/null 2>&1 ) &
fi

# Tailscale (only when a config enables it).
if [ -f "$FLASH/config.json" ] && [ -x /usr/local/sbin/tailscaled ]; then
  nohup /bin/bash "$FLASH/scripts/tailscale-watch.sh" >>/var/log/tanknas/tailscale.log 2>&1 &
  nohup /bin/bash "$FLASH/scripts/tailscale-net.sh" >>/var/log/tanknas/tailscale-net.log 2>&1 &
fi

# LAN devices: background status/auto-wake watcher + noVNC WebSocket gateway.
if [ -f "$FLASH/scripts/devices-watch.sh" ]; then
  /bin/bash "$FLASH/scripts/devices-watch.sh" start >>/var/log/tanknas/install.log 2>&1
fi
if [ -f "$FLASH/scripts/vnc-gateway.sh" ]; then
  /bin/bash "$FLASH/scripts/vnc-gateway.sh" start >>/var/log/tanknas/install.log 2>&1
fi

# Cloud gateway: OpenList (WebDAV) + rclone client, used for offsite backup.
if [ -f "$FLASH/scripts/cloud-setup.sh" ]; then
  /bin/bash "$FLASH/scripts/cloud-setup.sh" >>/var/log/tanknas/install.log 2>&1
fi

# Portable python (flash tarball -> tmpfs), used by the campus Srun auth daemon.
if [ -s "$FLASH/bin/python.tar.gz" ] && [ ! -x /usr/local/python/bin/python3 ]; then
  mkdir -p /usr/local/python
  if tar -xzf "$FLASH/bin/python.tar.gz" -C /usr/local/python --strip-components=1 >/dev/null 2>&1; then
    logger -t tanknas "portable python installed: $(/usr/local/python/bin/python3 -V 2>&1)"
  fi
fi

# Campus Srun auth monitor (only when enabled in campus/config.json).
if [ -f "$FLASH/campus/config.json" ] && command -v jq >/dev/null 2>&1 \
   && [ "$(jq -r '.enabled // false' "$FLASH/campus/config.json" 2>/dev/null)" = "true" ]; then
  /bin/bash "$FLASH/scripts/campus-watch.sh" start >>/var/log/tanknas/install.log 2>&1
fi

echo "$(date '+%F %T') start.sh done"
