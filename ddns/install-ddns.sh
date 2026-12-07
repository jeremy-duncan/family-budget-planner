#!/usr/bin/env bash
# Install the Cloudflare IPv6 dynamic DNS updater (cf-ddns6) as a systemd timer.
#
# Usage:
#   sudo ./install-ddns.sh --zone-id ZONE_ID --name budget.example.com [--iface IFACE] [--ttl 60] [--token-file FILE]
#
# Without --token-file you are prompted for the Cloudflare API token (input is hidden,
# so it does not land in your shell history). Re-running updates the settings; an
# existing token is kept if you press Enter at the prompt.

set -euo pipefail

SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CONF_DIR=/etc/cf-ddns6
ZONE_ID=""; NAME=""; IFACE=""; TTL=60; TOKEN_FILE=""

die() { echo "ERROR: $*" >&2; exit 1; }

while [[ $# -gt 0 ]]; do
    case "$1" in
        --zone-id) ZONE_ID="$2"; shift 2 ;;
        --name) NAME="$2"; shift 2 ;;
        --iface) IFACE="$2"; shift 2 ;;
        --ttl) TTL="$2"; shift 2 ;;
        --token-file) TOKEN_FILE="$2"; shift 2 ;;
        -h|--help) sed -n '2,10p' "$0"; exit 0 ;;
        *) die "Unknown option: $1" ;;
    esac
done

[[ $EUID -eq 0 ]] || die "Run with sudo"
[[ "$ZONE_ID" =~ ^[0-9a-f]{32}$ ]] || die "--zone-id must be the 32-character Zone ID from the domain's Overview page"
[[ "$NAME" =~ ^[A-Za-z0-9.-]+$ ]] || die "--name must be a DNS name such as budget.example.com"
[[ "$TTL" =~ ^[0-9]+$ ]] && { [[ "$TTL" -eq 1 ]] || [[ "$TTL" -ge 60 && "$TTL" -le 86400 ]]; } || die "--ttl must be 1 (automatic) or 60-86400"
if [[ -n "$IFACE" ]]; then ip link show dev "$IFACE" >/dev/null 2>&1 || die "Interface $IFACE not found"; fi
command -v python3 >/dev/null || apt-get install -y -q python3
command -v ip >/dev/null || die "the ip command (iproute2) is required"

# 0755 so the unprivileged service user can read config; the token stays 0600 and reaches
# the service through systemd LoadCredential (read by systemd as root).
install -d -m 0755 -o root -g root "$CONF_DIR"

if [[ -n "$TOKEN_FILE" ]]; then
    [[ -s "$TOKEN_FILE" ]] || die "$TOKEN_FILE is empty or missing"
    install -m 0600 -o root -g root "$TOKEN_FILE" "$CONF_DIR/token"
else
    prompt="Cloudflare API token (Zone DNS Edit for this zone)"
    [[ -s "$CONF_DIR/token" ]] && prompt+=" [Enter keeps the existing token]"
    read -r -s -p "$prompt: " TOKEN; echo
    if [[ -n "$TOKEN" ]]; then
        (umask 077; printf '%s\n' "$TOKEN" > "$CONF_DIR/token")
    fi
    unset TOKEN
    [[ -s "$CONF_DIR/token" ]] || die "No API token provided"
fi
chmod 0600 "$CONF_DIR/token"

cat > "$CONF_DIR/config" <<EOF
# cf-ddns6 settings (see /usr/local/sbin/cf-ddns6 --help)
CF_ZONE_ID=$ZONE_ID
CF_RECORD_NAME=$NAME
IFACE=$IFACE
TTL=$TTL
EOF
chmod 0644 "$CONF_DIR/config"

install -m 0755 "$SRC/cf-ddns6.py" /usr/local/sbin/cf-ddns6
install -m 0644 "$SRC/cf-ddns6.service" "$SRC/cf-ddns6.timer" /etc/systemd/system/

echo "==> Dry run (reads Cloudflare, changes nothing)"
CF_TOKEN_FILE="$CONF_DIR/token" python3 /usr/local/sbin/cf-ddns6 --config "$CONF_DIR/config" --dry-run

if [[ -d /run/systemd/system ]]; then
    systemctl daemon-reload
    echo "==> First update"
    systemctl start cf-ddns6.service || true
    journalctl -u cf-ddns6.service -n 5 --no-pager -o cat
    systemctl enable --now cf-ddns6.timer
    echo
    systemctl list-timers cf-ddns6.timer --no-pager
else
    echo "systemd is not running here; units installed but not started."
fi
