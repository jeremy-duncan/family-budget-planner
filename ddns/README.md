# cf-ddns6: Cloudflare dynamic DNS for IPv6

Keeps a Cloudflare AAAA record pointed at this server's current global IPv6 address, for hosts whose provider changes the IPv6 prefix. A systemd timer runs the check every 5 minutes (and 1 minute after boot). Each run reads the record from the Cloudflare API and writes only when the address has changed.

## Which address is published

From `ip -j -6 addr show scope global` (optionally limited to one interface):

- skipped: temporary (privacy) addresses, deprecated addresses (the old prefix after a change), tentative and DAD-failed addresses, and anything not globally routable (ULA `fd00::/8`, documentation ranges)
- preferred: a statically configured address first, then SLAAC/DHCPv6; ties go to the longest preferred lifetime

The address is only stable if its interface ID is stable. A SLAAC address built from the MAC (EUI-64) or a stable-privacy address keeps its interface ID across prefix changes; temporary privacy addresses do not, and are never published.

## Setup

1. **Check that the server reaches the Cloudflare API over IPv6:**

   ```bash
   curl -6 -sS -o /dev/null -w "%{http_code}\n" https://api.cloudflare.com/client/v4/
   ```

   Any three-digit HTTP code means it connected. `000` or an error means it cannot, and the updater will not work from this host.

2. **Find the Zone ID.** In the Cloudflare dashboard open **Domains**, select the domain, and on its **Overview** page copy **Zone ID** from the **API** section near the bottom.

3. **Create an API token** limited to this one zone. Go to **My Profile** > **API Tokens** (in the newer **Settings** view: **User settings** > **API credentials** > **API tokens**), select **Create token**, and use the **Edit zone DNS** template. Under **Zone Resources** choose **Include** > **Specific zone** > your domain. Select **Continue to summary**, then **Create token**, and copy the token right away, because it is shown only once.

4. **Install the updater** on the server and paste the token at the hidden prompt:

   ```bash
   cd family-budget-planner
   sudo ./ddns/install-ddns.sh --zone-id <ZONE_ID> --name budget.example.com
   ```

   Options: `--iface enp1s0` to take the address from one interface, `--ttl 60` for the TTL of a record the updater creates (1 = automatic, otherwise 60 to 86400), `--token-file FILE` instead of the prompt.

   The installer runs a dry run first (it reads Cloudflare and changes nothing), then the first real update, then enables the timer. If no AAAA record exists yet, the first run creates one with proxying off.

5. **Confirm:**

   ```bash
   systemctl list-timers cf-ddns6.timer
   journalctl -u cf-ddns6.service -n 20
   sudo /usr/local/sbin/cf-ddns6 --dry-run
   ```

## Keep the record DNS only (grey cloud)

The updater warns if the record is proxied. With proxying on, browsers connect to Cloudflare, not to this server: they get Cloudflare's certificate, and this server's ML-DSA and ECDSA certificates and TLS profile apply only to the leg between Cloudflare and the server. Proxying does let IPv4-only visitors reach an IPv6-only server, so it is a trade-off; the updater leaves the setting as you chose it.

## Files

| Path | Contents |
|---|---|
| `/usr/local/sbin/cf-ddns6` | the updater (Python 3, standard library only) |
| `/etc/cf-ddns6/config` | zone ID, record name, interface, TTL (0644) |
| `/etc/cf-ddns6/token` | API token (0600 root) |
| `/etc/systemd/system/cf-ddns6.service`, `.timer` | systemd units |

The service runs as a throwaway unprivileged user (`DynamicUser=yes`) with a read-only filesystem and no capabilities. The token is not readable by that user directly: systemd reads it as root and hands it to the service as a credential (`LoadCredential=`).

Change settings by re-running `install-ddns.sh`; press Enter at the token prompt to keep the existing token. To remove: `sudo systemctl disable --now cf-ddns6.timer`, then delete the files above.

## Errors you may see in the journal

| Message | Meaning |
|---|---|
| `Authentication error` | token wrong, expired, or not scoped to this zone |
| `2 AAAA records exist for ...` | more than one AAAA record with this name; delete the extras in the dashboard |
| `No usable global IPv6 address found` | only temporary, deprecated or ULA addresses present (for example during a renumbering) |
| `Cannot reach Cloudflare API` | no route to `api.cloudflare.com` over IPv6 from this host |
