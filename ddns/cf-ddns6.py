#!/usr/bin/env python3
"""Keep a Cloudflare AAAA record pointed at this host's current global IPv6 address.

Run by cf-ddns6.timer every few minutes. Each run:
  1. picks this host's stable global IPv6 address from `ip -j -6 addr`
     (skips temporary/privacy, deprecated, tentative and non-global addresses),
  2. reads the AAAA record from the Cloudflare API,
  3. updates it only if the address changed (creates it if missing).

Configuration: /etc/cf-ddns6/config (KEY=VALUE lines)
  CF_ZONE_ID=      Zone ID from the domain's Overview page in the Cloudflare dashboard (required)
  CF_RECORD_NAME=  Full record name, e.g. budget.example.com (required)
  IFACE=           Interface to take the address from (optional; default: any)
  TTL=             TTL for a newly created record: 60-86400, or 1 for automatic (optional; default 60)
API token (Zone DNS Edit, scoped to the zone): /etc/cf-ddns6/token, passed in by
systemd as the credential "token", or read from the path in CF_TOKEN_FILE.

Options: --dry-run (show what would change, change nothing), --config PATH
"""

import argparse
import ipaddress
import json
import os
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

API_BASE = os.environ.get("CF_API_BASE", "https://api.cloudflare.com/client/v4")
TIMEOUT = 20
SKIP_FLAGS = ("temporary", "deprecated", "tentative", "dadfailed")


def log(msg):
    print(msg, flush=True)


def read_config(path):
    cfg = {}
    with open(path, encoding="utf-8") as f:
        for line in f:
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, v = line.split("=", 1)
            cfg[k.strip()] = v.strip().strip('"').strip("'")
    for key in ("CF_ZONE_ID", "CF_RECORD_NAME"):
        if not cfg.get(key):
            raise SystemExit(f"{path}: {key} is required")
    return cfg


def read_token():
    cred_dir = os.environ.get("CREDENTIALS_DIRECTORY")
    path = os.path.join(cred_dir, "token") if cred_dir else os.environ.get("CF_TOKEN_FILE", "/etc/cf-ddns6/token")
    with open(path, encoding="utf-8") as f:
        token = f.read().strip()
    if not token:
        raise SystemExit(f"API token file {path} is empty")
    return token


def ip_addr_json(iface):
    cmd = ["ip", "-j", "-6", "addr", "show", "scope", "global"]
    if iface:
        cmd += ["dev", iface]
    out = subprocess.run(cmd, check=True, capture_output=True, text=True).stdout
    return json.loads(out or "[]")


def pick_address(links):
    """Return the best stable global IPv6 address, or None.

    Preference: static (no "dynamic" flag) over SLAAC/DHCPv6, then the longest
    preferred lifetime. Temporary (privacy), deprecated, tentative and DAD-failed
    addresses, and anything not globally routable (ULA, documentation), are skipped.
    """
    candidates = []
    for link in links:
        for a in link.get("addr_info", []):
            if a.get("family") != "inet6" or a.get("scope") != "global":
                continue
            if any(a.get(flag) for flag in SKIP_FLAGS):
                continue
            try:
                addr = ipaddress.IPv6Address(a.get("local", ""))
            except ValueError:
                continue
            if not addr.is_global:
                continue
            static = 0 if a.get("dynamic") else 1
            pref = a.get("preferred_life_time", 0)
            pref = pref if isinstance(pref, int) else 0
            candidates.append((static, pref, str(addr), link.get("ifname", "?")))
    if not candidates:
        return None, None
    candidates.sort(reverse=True)
    return candidates[0][2], candidates[0][3]


def api(token, method, path, body=None):
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(API_BASE + path, data=data, method=method, headers={
        "Authorization": f"Bearer {token}",
        "Content-Type": "application/json",
        "User-Agent": "cf-ddns6/1.0",
    })
    try:
        with urllib.request.urlopen(req, timeout=TIMEOUT) as r:
            payload = json.load(r)
    except urllib.error.HTTPError as e:
        try:
            payload = json.load(e)
        except Exception:
            raise SystemExit(f"Cloudflare API {method} {path}: HTTP {e.code}")
    except urllib.error.URLError as e:
        raise SystemExit(f"Cannot reach Cloudflare API ({API_BASE}): {e.reason}")
    if not payload.get("success"):
        errs = "; ".join(f"{x.get('code')}: {x.get('message')}" for x in payload.get("errors", []))
        raise SystemExit(f"Cloudflare API {method} {path} failed: {errs or payload}")
    return payload["result"]


def main():
    ap = argparse.ArgumentParser(description="Update a Cloudflare AAAA record with this host's IPv6 address.")
    ap.add_argument("--config", default="/etc/cf-ddns6/config")
    ap.add_argument("--dry-run", action="store_true")
    args = ap.parse_args()

    cfg = read_config(args.config)
    zone, name = cfg["CF_ZONE_ID"], cfg["CF_RECORD_NAME"].rstrip(".").lower()
    ttl = int(cfg.get("TTL") or 60)

    addr, iface = pick_address(ip_addr_json(cfg.get("IFACE")))
    if not addr:
        raise SystemExit("No usable global IPv6 address found (temporary, deprecated and ULA addresses are ignored)")

    token = read_token()
    records = api(token, "GET", f"/zones/{zone}/dns_records?type=AAAA&name.exact={urllib.parse.quote(name)}")
    if len(records) > 1:
        raise SystemExit(f"{len(records)} AAAA records exist for {name}; leave exactly one")

    if not records:
        if args.dry_run:
            log(f"[dry run] would create AAAA {name} -> {addr} (from {iface})")
            return
        rec = api(token, "POST", f"/zones/{zone}/dns_records", {
            "type": "AAAA", "name": name, "content": addr, "ttl": ttl, "proxied": False,
            "comment": "managed by cf-ddns6",
        })
        log(f"Created AAAA {name} -> {rec['content']} (from {iface})")
        return

    rec = records[0]
    if rec.get("proxied"):
        log(f"WARNING: {name} is proxied through Cloudflare; visitors get Cloudflare's certificate, not this server's ML-DSA/ECDSA certificates")
    if ipaddress.IPv6Address(rec["content"]) == ipaddress.IPv6Address(addr):
        log(f"AAAA {name} already {addr}; no change")
        return
    if args.dry_run:
        log(f"[dry run] would update AAAA {name}: {rec['content']} -> {addr} (from {iface})")
        return
    new = api(token, "PATCH", f"/zones/{zone}/dns_records/{rec['id']}", {"content": addr})
    log(f"Updated AAAA {name}: {rec['content']} -> {new['content']} (from {iface})")


if __name__ == "__main__":
    try:
        main()
    except subprocess.CalledProcessError as e:
        sys.exit(f"`{' '.join(e.cmd)}` failed: {e.stderr.strip()}")
