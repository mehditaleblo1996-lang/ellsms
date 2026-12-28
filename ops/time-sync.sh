#!/usr/bin/env bash
# Keeps this server's clock equal to world time, with chrony (docs/health-watchdog.md «Server clock»).
# Containers have no clock of their own: they read the host's. Run it on every server that hosts
# ELLSMS or its database.
#
#   sudo ./ops/time-sync.sh           install chrony if needed, set the servers, correct the clock now
#   ./ops/time-sync.sh --check        only show the current state
#
# Other servers (e.g. a provider's own, when outbound UDP 123 is closed):
#   sudo NTP_SERVERS="ntp1.example.net ntp2.example.net" ./ops/time-sync.sh
set -euo pipefail

SERVERS="${NTP_SERVERS:-0.pool.ntp.org 1.pool.ntp.org 2.pool.ntp.org time.cloudflare.com}"

if [ "${1:-}" = "--check" ]; then
  date -u '+UTC now: %Y-%m-%d %H:%M:%S'
  if command -v chronyc >/dev/null 2>&1; then chronyc -n tracking; chronyc -n sources; else timedatectl; fi
  exit 0
fi
[ $# -eq 0 ] || { echo "Usage: $0 [--check]" >&2; exit 2; }
[ "$(id -u)" -eq 0 ] || { echo "Run it as root: sudo $0" >&2; exit 1; }
for server in $SERVERS; do
  [[ "$server" =~ ^[A-Za-z0-9.:-]+$ ]] || { echo "Bad server name: $server" >&2; exit 2; }
done

if ! command -v chronyd >/dev/null 2>&1; then
  echo "==> Installing chrony..."
  if command -v apt-get >/dev/null 2>&1; then
    apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq chrony
  elif command -v dnf >/dev/null 2>&1; then dnf install -y -q chrony
  elif command -v yum >/dev/null 2>&1; then yum install -y -q chrony
  else echo "No apt-get, dnf or yum here: install chrony by hand, then run this again." >&2; exit 1
  fi
fi

# Debian/Ubuntu read /etc/chrony/chrony.conf, RHEL and its relatives /etc/chrony.conf.
CONF=/etc/chrony.conf
[ -f /etc/chrony/chrony.conf ] && CONF=/etc/chrony/chrony.conf
[ -f "$CONF" ] || { echo "$CONF not found." >&2; exit 1; }
[ -f "$CONF.before-ellsms" ] || cp -p "$CONF" "$CONF.before-ellsms"
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT
sed '/^# ELLSMS time servers: begin$/,/^# ELLSMS time servers: end$/d' "$CONF" > "$tmp"
{
  echo "# ELLSMS time servers: begin"
  for server in $SERVERS; do echo "server $server iburst"; done
  echo "# ELLSMS time servers: end"
} >> "$tmp"
cat "$tmp" > "$CONF"

service=chronyd
systemctl cat chronyd.service >/dev/null 2>&1 || service=chrony
systemctl enable "$service" >/dev/null 2>&1 || true
systemctl restart "$service"

echo "==> Waiting for the time servers..."
if ! chronyc waitsync 12 0 0 5 >/dev/null; then
  chronyc -n sources || true
  echo "!! No time server answered. Open outbound UDP port 123, or give reachable servers with NTP_SERVERS." >&2
  exit 1
fi
# Correct what is left at once instead of slowly.
chronyc makestep >/dev/null
chronyc -n tracking
echo "==> Clock synchronized; chrony keeps it so, also after a reboot."
