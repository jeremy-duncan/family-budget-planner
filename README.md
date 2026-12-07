# Family Budget Planner

A self-hosted web application for a household budget (for example "Duncan Family Budget"). Enter or import every income and expense line, edit it, and model what-if scenarios such as a raise, a lost income, inflation or a new car payment. Scenarios are saved in PostgreSQL and graphed month by month against the current budget.

Platform: Ubuntu 26.04 LTS, Apache 2.4.66 with PHP 8.5, PostgreSQL 18, OpenSSL 3.5.5. TLS uses post-quantum algorithms: ML-KEM (FIPS 203) key exchange and ML-DSA (FIPS 204) certificates.

## Features

- **Budgets with pay periods.** Amount columns match how you are paid (default "1st Pay" and "2nd Pay"; any 1 to 12 columns). Monthly totals are the sum of the columns. Per-period "Remaining" matches the Total Expenses / Remaining block of a typical budget spreadsheet.
- **Spreadsheet import (.xlsx).** Reads a budget workbook, shows a preview, and flags any TOTALS cell that does not match its line items before saving.
- **Line item editor.** Add, rename and remove items and categories, and move an item to another category with the dropdown next to its name, with live totals. Each item can end after N months (for example a card that is "DONE IN 3 MOS").
- **Scenarios.** Saved, named sets of changes applied in order:
  - targets: all income, all expenses, one category, one item, or a new income or expense item
  - changes: percent, annual percent compounding monthly, plus or minus dollars per month, or set to a dollar amount
  - optional start and end month, horizon (1 to 360 months) and starting balance
- **Built-in scenarios** added to every budget: current budget, raise +5%, raise +10% in 6 months, income cut -20%, expenses +10%, inflation +4%/yr, cost of living (income +3%/yr, expenses +4%/yr), $2,500 emergency, lose the smaller income, and debt paid off after 6 months. "Restore built-in scenarios" re-adds any you deleted.
- **Charts:** income, expenses and remaining by pay period; expenses by category; cumulative balance and monthly net against the current budget; expenses by category per month; side-by-side comparison of any scenarios. A quick what-if slider can be saved as a scenario.
- **CSV export** of the budget.
- **Users, roles and MFA.** Administrators add users from the Users page; each new user gets a generated temporary password and, at first sign-in, must enroll Google Authenticator (or any TOTP app), save 10 one-time recovery codes, and choose their own password. Roles are Administrator, Editor and Viewer (see [Users, roles and MFA](#users-roles-and-mfa)).
- **Private budgets with sharing.** A budget is visible to its owner, to users it is shared with (view or edit), and to administrators.

## Install

On a fresh Ubuntu 26.04 server:

```bash
git clone https://github.com/jeremy-duncan/family-budget-planner.git
cd family-budget-planner
sudo ./install.sh --server-name budget.example.com --admin-user jeremy
```

This installs the packages, creates the `budgetapp` database and role with a random password, deploys the app to `/opt/budgetapp`, writes `/etc/budgetapp/config.php`, creates a private ML-DSA and ECDSA PKI in `/etc/ssl/budgetapp`, configures Apache, opens 80/tcp and 443/tcp in ufw (IPv4 and IPv6), prompts for the admin password, and finishes by testing TLS handshakes on 127.0.0.1 and ::1.

Useful options (`sudo ./install.sh --help` lists them all):

| Option | Purpose |
|---|---|
| `--alias NAME` | Extra DNS name for the certificate and ServerAlias (repeatable) |
| `--ip ADDR` | IPv4 or IPv6 address to add to a generated certificate (repeatable) |
| `--profile hybrid\|pqc-kex\|cnsa2` | TLS profile (below) |
| `--mldsa-cert/--mldsa-key/--mldsa-chain` | Use your own ML-DSA certificate |
| `--ecdsa-cert/--ecdsa-key/--ecdsa-chain` | Use your own classical fallback certificate |
| `--allow-registration` | Let visitors create accounts |
| `--no-firewall` | Skip ufw rules |

Add other users from the **Users** page in the app (see [Users, roles and MFA](#users-roles-and-mfa)).

### Upgrade

Changes to `sql/schema.sql`, `app/lib/` or the Apache config need the installer; changes only under `app/public/` can be copied instead (`sudo cp -r --no-preserve=ownership,mode app/public/. /opt/budgetapp/public/`). When in doubt, run the installer:

```bash
cd family-budget-planner
git pull
sudo ./install.sh --server-name budget.example.com
```

Re-running keeps the database password, the MFA encryption key (`secret_key`), all data and existing certificates. Schema changes in `sql/schema.sql` are written to be re-runnable (`IF NOT EXISTS`), so the installer upgrades the database in place.

### Backup and restore

```bash
sudo -u postgres pg_dump -Fc budgetapp > budgetapp-$(date +%F).dump
sudo -u postgres pg_restore --clean --if-exists -d budgetapp < budgetapp-2027-01-15.dump
```

## Users, roles and MFA

| Role | Can do |
|---|---|
| Administrator | Everything an Editor can, on every budget; manage users and roles; view the audit log |
| Editor | Create and import budgets; edit, share and delete their own; edit budgets shared with them for editing; view budgets shared for viewing |
| Viewer | View budgets shared with them and try what-if changes without saving; cannot create or change anything |

A Viewer only ever gets view access, even when a budget is shared with them for editing. Access is enforced on the server for every request; controls a user cannot use are hidden.

**Adding a user (Users page):** enter a username, name and role. A 20-character temporary password is generated and shown once; give it to the user privately. Their first sign-in goes: password, then scan the QR code with Google Authenticator and enter a code, then save the 10 recovery codes, then choose a new password (at least 15 characters, not containing the username). The temporary password stops working once they do.

**Signing in:** password, then the 6-digit authenticator code. A code is accepted for its 30-second window and one window either side (clock drift), and only once. A recovery code (format `ABCDE-FGHJK`) can be used in place of the authenticator code, once each. Five failed password or code attempts lock the account for 15 minutes.

**Administrator actions per user:** change role, disable or enable (a disabled user's open sessions end immediately), reset password (new temporary password, change forced at next sign-in), reset MFA (they enroll again at next sign-in), unlock, delete (their budgets must be given to an active Editor or Administrator). An administrator cannot change, disable or delete their own account, and the last active administrator cannot be removed.

**Account page (every user):** change password, create new recovery codes, or move to a new phone. Each needs a current authenticator code or a recovery code.

**Audit log (administrators):** sign-ins, failed password and code attempts, MFA enrollment and resets, recovery code use, user and role changes, budget sharing, and deletions, with the source IP address.

**Locked out completely** (the only administrator lost their phone and recovery codes): on the server,

```bash
sudo -u www-data php /opt/budgetapp/bin/create-user.php jeremy --reset-mfa
```

then sign in and enroll again. The same tool creates users (`create-user.php alice "Alice Duncan" --role editor`) and resets passwords from the command line.

**Storage:** passwords are Argon2id hashes. Authenticator secrets are encrypted (libsodium secretbox) with `secret_key` from `/etc/budgetapp/config.php`; recovery codes are stored as keyed HMAC-SHA256 hashes. Back up `config.php` with the database: without `secret_key`, every user must re-enroll MFA.

**Upgrading from a version without users and roles:** the earliest account becomes an Administrator, all other accounts become Editors, and every account must enroll an authenticator app at its next sign-in. Budgets stay private to their owners until shared.

## Post-quantum TLS

Apache serves TLS 1.3 only. Key exchange uses ML-KEM groups from OpenSSL 3.5. Two certificates are loaded side by side: an ML-DSA certificate and an ECDSA P-384 certificate. During each handshake OpenSSL picks the certificate that matches the signature algorithms the client offers.

| Profile | Key exchange groups | Cipher suites | Certificates | Who can connect |
|---|---|---|---|---|
| `hybrid` (default) | X25519MLKEM768, SecP384r1MLKEM1024, SecP256r1MLKEM768, then X25519, secp384r1, secp256r1 | AES-256-GCM, ChaCha20-Poly1305, AES-128-GCM | ML-DSA-65 + ECDSA P-384 | Everyone; PQC key exchange whenever the client supports it |
| `pqc-kex` | ML-KEM groups only (X25519MLKEM768, SecP384r1MLKEM1024, SecP256r1MLKEM768, MLKEM1024, MLKEM768) | same as hybrid | ML-DSA-65 + ECDSA P-384 | Current browsers and OpenSSL 3.5 clients; clients without ML-KEM are refused |
| `cnsa2` | SecP384r1MLKEM1024, MLKEM1024 | AES-256-GCM only | ML-DSA-87 only | Only clients configured for ML-KEM-1024 and ML-DSA-87 |

Results observed on Ubuntu 26.04 (OpenSSL 3.5.5, Apache 2.4.66):

- OpenSSL 3.5 client offering ML-DSA: X25519MLKEM768 key exchange, ML-DSA-65 certificate
- client offering only ECDSA/RSA signatures (as browsers do): X25519MLKEM768 key exchange, ECDSA P-384 certificate
- OpenSSL 3.0 client (no PQC support), hybrid profile: X25519, ECDSA; refused under pqc-kex
- cnsa2 profile: SecP384r1MLKEM1024 or MLKEM1024, ML-DSA-87, TLS_AES_256_GCM_SHA384; AES-128-only and X25519MLKEM768-only clients refused

Notes:

- **Stock OpenSSL 3.5 clients do not offer ML-KEM-1024 by default.** Under `cnsa2`, clients must request it, for example `curl --curves SecP384r1MLKEM1024` or `openssl s_client -groups SecP384r1MLKEM1024`.
- **Tools built on OpenSSL 3.5 (curl, wget and others on Ubuntu 26.04) offer ML-DSA, so they receive the ML-DSA certificate** and must trust the ML-DSA root (`/etc/ssl/budgetapp/ca-mldsa.crt` for the generated PKI). Browsers receive the ECDSA certificate and must trust `ca-ecdsa.crt`.
- Browser support for ML-DSA certificates is still arriving. That is why the hybrid and pqc-kex profiles keep an ECDSA certificate.

### Certificates

Without certificate options, `install.sh` runs `pqc/make-pqc-certs.sh ca`. That creates two private root CAs and two server certificates in `/etc/ssl/budgetapp`:

| File | Algorithm |
|---|---|
| `ca-mldsa.crt` / `ca-mldsa.key` | ML-DSA-87 root CA |
| `ca-ecdsa.crt` / `ca-ecdsa.key` | ECDSA P-384 root CA |
| `server-mldsa.crt` / `.key` | ML-DSA-65 server certificate (ML-DSA-87 under `cnsa2`) |
| `server-ecdsa.crt` / `.key` | ECDSA P-384 server certificate |

Import the CA certificates into your clients. After issuing certificates, move the `ca-*.key` files somewhere offline.

**To use your own CA:** create keys and CSRs, have your CA sign them, then install with your signed certificates:

```bash
sudo ./pqc/make-pqc-certs.sh csr --out /root/budget-csr --dns budget.example.com --ip 192.0.2.10 --ip 2001:db8::10
# submit /root/budget-csr/server-mldsa.csr and server-ecdsa.csr to your CA, then:
sudo ./install.sh --server-name budget.example.com \
  --mldsa-cert /root/budget-csr/signed-mldsa.crt --mldsa-key /root/budget-csr/server-mldsa.key --mldsa-chain /root/budget-csr/mldsa-chain.pem \
  --ecdsa-cert /root/budget-csr/signed-ecdsa.crt --ecdsa-key /root/budget-csr/server-ecdsa.key --ecdsa-chain /root/budget-csr/ecdsa-chain.pem
```

The installer refuses a certificate whose key does not match, and an ML-DSA slot that does not hold an ML-DSA certificate. The fallback slot accepts ECDSA or RSA.

**To renew** generated certificates, delete `server-*.crt` from `/etc/ssl/budgetapp` and re-run the installer. The CAs and server keys are kept; delete the server keys too if you want to rotate them.

### IPv6

For a host whose IPv6 prefix changes (dynamic addressing), install the Cloudflare updater in [`ddns/`](ddns/README.md) so the AAAA record follows the address. Do not pass `--ip` to `install.sh` on such a host: keep only DNS names in the certificate.

`ports.conf` (`Listen 80`, `Listen 443`) binds all IPv4 and IPv6 addresses. The ufw rules apply to both families when `IPV6=yes` in `/etc/default/ufw` (the Ubuntu default); the installer warns if it is not. PostgreSQL listens on localhost only. The installer's final check tests the handshake on `127.0.0.1` and `[::1]` and lists the listening sockets.

## Spreadsheet import rules

The first sheet is the budget:

- A header row with column A empty and pay-period names in B, C, ... (for example "1st PAY", "2nd PAY") sets the amount columns.
- Rows above the first section heading are income.
- An all-caps row with no amounts ("HOUSING", "AUTO", "CREDIT/LOAN") starts an expense category.
- Rows named TOTALS or Net Income, and rows of SUM() formulas, are skipped. Their values are compared with the line items, and any mismatch is shown before you save.
- A cell that points to another sheet (for example `=expenses!B28`) imports that sheet's Payee/amount rows as their own category, in the same pay-period column.
- Text to the right of an item becomes its note. "DONE IN 3 MOS" also ends the item after month 3.
- Text above the header row (for example "Duncan Budget") is suggested as the budget name.

## Security

- PDO prepared statements throughout; the application role owns only its own database
- CSRF tokens on every form; session cookie `Secure`, `HttpOnly`, `SameSite=Strict`; 30 minute idle timeout
- Argon2id password hashes (15 character minimum); TOTP MFA required for every account, with encrypted secrets, replay protection and one-time recovery codes; 5 failed password or code attempts lock an account for 15 minutes
- Role-based access control checked on the server for every page and action; a security audit log in the database
- Content Security Policy with no inline scripts or styles; HSTS, nosniff, frame denial and no-referrer headers
- Chart.js 4.6.3 and qrcode-generator 2.0.4 are bundled locally, so pages load nothing from outside the server
- Code, CLI tools and SQL live outside the web root; config is `root:www-data` mode 0640
- Spreadsheet uploads are limited to 5 MB `.xlsx` files and parsed without loading external entities; CSV export neutralizes formula-like cells

## Layout

```
install.sh                 Ubuntu 26.04 installer (idempotent)
apache/budgetapp.conf.in   Apache site template
pqc/make-pqc-certs.sh      ML-DSA / ECDSA PKI and CSR tool
ddns/                      Cloudflare IPv6 dynamic DNS updater (systemd timer)
sql/schema.sql             PostgreSQL schema (re-runnable)
app/public/                Web root: pages, CSS, JS, bundled Chart.js
app/lib/                   Bootstrap, projection engine, .xlsx importer
app/bin/create-user.php    Create users, reset passwords, break-glass MFA reset
app/config.sample.php      Configuration reference
```

## How projections work

Each month starts from the budget's line items (an item with "Ends after" N months drops to zero after month N). Every scenario change that is active that month is then applied in its listed order:

- **percent** multiplies the amounts in scope
- **annual percent** multiplies by (1 + rate) ^ ((month - start) / 12)
- **plus or minus $** adds a monthly amount to the scope
- **set to $** makes the scope's monthly total equal the value

Net is income minus expenses, and the balance accumulates net from the scenario's starting balance.

## License

Chart.js is MIT licensed (`app/public/assets/chart.js-LICENSE.md`). qrcode-generator by Kazuhiko Arase is MIT licensed (header of `app/public/assets/qrcode.js`).
