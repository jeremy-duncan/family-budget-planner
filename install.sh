#!/usr/bin/env bash
# Family Budget Planner installer for Ubuntu 26.04 LTS
# Installs Apache 2.4 + PHP, PostgreSQL 18, the application, and post-quantum TLS.
#
# Usage:
#   sudo ./install.sh --server-name budget.example.com [options]
#
# Options:
#   --server-name NAME     DNS name users browse to (required; first certificate SAN)
#   --alias NAME           Extra DNS name (repeatable; added to the certificate and ServerAlias)
#   --ip ADDR              IPv4 or IPv6 address to include in a generated certificate (repeatable)
#   --profile P            TLS profile: hybrid (default), pqc-kex or cnsa2 (see README)
#   --mldsa-cert FILE      Your ML-DSA server certificate (PEM)    } supply your own certificates;
#   --mldsa-key FILE       Its private key                        } without these, a private
#   --mldsa-chain FILE     Its CA chain (optional)                 } ML-DSA and ECDSA PKI is created
#   --ecdsa-cert FILE      Your ECDSA/RSA fallback certificate     } with pqc/make-pqc-certs.sh
#   --ecdsa-key FILE       Its private key
#   --ecdsa-chain FILE     Its CA chain (optional)
#   --admin-user NAME      Create this administrator (prompts for the password)
#   --allow-registration   Let visitors create their own accounts
#   --app-dir DIR          Install location (default /opt/budgetapp)
#   --no-firewall          Do not add ufw rules
#
# Re-running is safe: the database password, data and existing certificates are kept.

set -euo pipefail

SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR=/opt/budgetapp
CONF_DIR=/etc/budgetapp
SSL_DIR=/etc/ssl/budgetapp
DB_NAME=budgetapp
DB_USER=budgetapp
SERVER_NAME=""
ALIASES=()
IPS=()
PROFILE=hybrid
MLDSA_CERT=""; MLDSA_KEY=""; MLDSA_CHAIN=""
ECDSA_CERT=""; ECDSA_KEY=""; ECDSA_CHAIN=""
ADMIN_USER=""
ALLOW_REG=false
FIREWALL=true

die() { echo "ERROR: $*" >&2; exit 1; }
step() { echo; echo "==> $*"; }

while [[ $# -gt 0 ]]; do
    case "$1" in
        --server-name) SERVER_NAME="$2"; shift 2 ;;
        --alias) ALIASES+=("$2"); shift 2 ;;
        --ip) IPS+=("$2"); shift 2 ;;
        --profile) PROFILE="$2"; shift 2 ;;
        --mldsa-cert) MLDSA_CERT="$2"; shift 2 ;;
        --mldsa-key) MLDSA_KEY="$2"; shift 2 ;;
        --mldsa-chain) MLDSA_CHAIN="$2"; shift 2 ;;
        --ecdsa-cert) ECDSA_CERT="$2"; shift 2 ;;
        --ecdsa-key) ECDSA_KEY="$2"; shift 2 ;;
        --ecdsa-chain) ECDSA_CHAIN="$2"; shift 2 ;;
        --admin-user) ADMIN_USER="$2"; shift 2 ;;
        --allow-registration) ALLOW_REG=true; shift ;;
        --app-dir) APP_DIR="$2"; shift 2 ;;
        --no-firewall) FIREWALL=false; shift ;;
        -h|--help) sed -n '2,26p' "$0"; exit 0 ;;
        *) die "Unknown option: $1 (see --help)" ;;
    esac
done

[[ $EUID -eq 0 ]] || die "Run with sudo: sudo ./install.sh --server-name NAME"
[[ -n "$SERVER_NAME" ]] || die "--server-name is required"
[[ "$SERVER_NAME" =~ ^[A-Za-z0-9.-]+$ ]] || die "--server-name must be a DNS name"
case "$PROFILE" in hybrid|pqc-kex|cnsa2) ;; *) die "--profile must be hybrid, pqc-kex or cnsa2" ;; esac
if [[ -n "$MLDSA_CERT$MLDSA_KEY" ]]; then
    [[ -f "$MLDSA_CERT" && -f "$MLDSA_KEY" ]] || die "--mldsa-cert and --mldsa-key must both name existing files"
fi
if [[ -n "$ECDSA_CERT$ECDSA_KEY" ]]; then
    [[ -f "$ECDSA_CERT" && -f "$ECDSA_KEY" ]] || die "--ecdsa-cert and --ecdsa-key must both name existing files"
fi

# Service control that works with systemd, and in containers or chroots without it.
have_systemd() { [[ -d /run/systemd/system ]]; }
svc() { # svc start|restart|enable NAME
    if have_systemd; then
        systemctl "$1" "$2"
    elif [[ "$1" != enable ]]; then
        case "$2" in
            apache2) apache2ctl "$1" ;;
            postgresql) for v in /etc/postgresql/*/main; do v=${v#/etc/postgresql/}; v=${v%/main}; pg_ctlcluster "$v" main "$1" || true; done ;;
        esac
    fi
}

step "Checking platform"
. /etc/os-release
[[ "${ID:-}" == ubuntu ]] || echo "WARNING: built for Ubuntu 26.04; found ${PRETTY_NAME:-unknown}"
[[ "${VERSION_ID:-}" == 26.04 ]] || echo "WARNING: built for Ubuntu 26.04; found ${VERSION_ID:-unknown}"

step "Installing packages"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -y -q apache2 libapache2-mod-php php-pgsql php-xml php-zip php-mbstring postgresql openssl ca-certificates curl

ver=$(openssl version | awk '{print $2}'); maj=${ver%%.*}; r=${ver#*.}; min=${r%%.*}
(( maj > 3 || (maj == 3 && min >= 5) )) || die "OpenSSL $ver found; ML-KEM/ML-DSA need OpenSSL 3.5 or later"
echo "OpenSSL $ver (ML-KEM and ML-DSA available)"

step "Installing application to $APP_DIR"
install -d -m 0755 "$APP_DIR"
cp -a "$SRC/app/lib" "$SRC/app/public" "$SRC/app/bin" "$APP_DIR/"
install -d -m 0755 "$APP_DIR/sql"
cp "$SRC/sql/schema.sql" "$APP_DIR/sql/"
chown -R root:root "$APP_DIR"
find "$APP_DIR" -type d -exec chmod 0755 {} +
find "$APP_DIR" -type f -exec chmod 0644 {} +

step "Configuring PostgreSQL"
svc enable postgresql
svc start postgresql
for _ in $(seq 1 30); do
    runuser -u postgres -- psql -tAc 'SELECT 1' >/dev/null 2>&1 && break
    sleep 1
done
runuser -u postgres -- psql -tAc 'SELECT 1' >/dev/null || die "PostgreSQL is not answering"

install -d -m 0750 -o root -g www-data "$CONF_DIR"
DB_PASS=""
SECRET_KEY=""
if [[ -f "$CONF_DIR/config.php" ]]; then
    DB_PASS=$(php -r '$c = require $argv[1]; echo $c["db_pass"] ?? "";' "$CONF_DIR/config.php")
    # The MFA encryption key must survive re-runs, or every enrolled authenticator stops working.
    SECRET_KEY=$(php -r '$c = require $argv[1]; echo $c["secret_key"] ?? "";' "$CONF_DIR/config.php")
fi
[[ -n "$SECRET_KEY" ]] || SECRET_KEY=$(openssl rand -base64 32)
[[ -n "$DB_PASS" && "$DB_PASS" != CHANGE_ME ]] || DB_PASS=$(openssl rand -base64 36 | tr -d '/+=\n' | cut -c1-40)

if [[ "$(runuser -u postgres -- psql -tAc "SELECT 1 FROM pg_roles WHERE rolname = '$DB_USER'")" == 1 ]]; then
    runuser -u postgres -- psql -v ON_ERROR_STOP=1 -q --set=pw="$DB_PASS" <<SQL
ALTER ROLE $DB_USER WITH LOGIN PASSWORD :'pw';
SQL
else
    runuser -u postgres -- psql -v ON_ERROR_STOP=1 -q --set=pw="$DB_PASS" <<SQL
CREATE ROLE $DB_USER WITH LOGIN PASSWORD :'pw';
SQL
fi
if [[ "$(runuser -u postgres -- psql -tAc "SELECT 1 FROM pg_database WHERE datname = '$DB_NAME'")" != 1 ]]; then
    runuser -u postgres -- createdb -O "$DB_USER" -E UTF8 "$DB_NAME"
fi
# Schema objects are created as the application role so it owns them.
runuser -u postgres -- psql -v ON_ERROR_STOP=1 -q -d "$DB_NAME" -c "SET client_min_messages = warning" -c "SET ROLE $DB_USER" -f "$APP_DIR/sql/schema.sql"
runuser -u postgres -- psql -q -d "$DB_NAME" -c "REVOKE ALL ON DATABASE $DB_NAME FROM PUBLIC"

step "Writing $CONF_DIR/config.php"
umask 027
cat > "$CONF_DIR/config.php" <<PHP
<?php
// Written by install.sh. Contains secrets; keep this file mode 0640 root:www-data.
return [
    'app_name'             => 'Family Budget Planner',
    'db_dsn'               => 'pgsql:host=localhost;port=5432;dbname=$DB_NAME',
    'db_user'              => '$DB_USER',
    'db_pass'              => '$DB_PASS',
    // Encrypts MFA secrets in the database. Back it up with the database; if it is lost,
    // every user must re-enroll MFA (sudo -u www-data php $APP_DIR/bin/create-user.php USER --reset-mfa).
    'secret_key'           => '$SECRET_KEY',
    'allow_registration'   => $ALLOW_REG,
    'session_idle_minutes' => 30,
];
PHP
umask 022
chown root:www-data "$CONF_DIR/config.php"
chmod 0640 "$CONF_DIR/config.php"

step "Setting up TLS certificates ($PROFILE profile)"
install -d -m 0750 -o root -g root "$SSL_DIR"
match_key() { # cert key -> 0 if the key belongs to the certificate
    [[ "$(openssl x509 -in "$1" -noout -pubkey | openssl pkey -pubin -outform DER | sha256sum)" == \
       "$(openssl pkey -in "$2" -pubout -outform DER | sha256sum)" ]]
}
if [[ -n "$MLDSA_CERT" ]]; then
    match_key "$MLDSA_CERT" "$MLDSA_KEY" || die "ML-DSA certificate and key do not match"
    openssl x509 -in "$MLDSA_CERT" -noout -text | grep -q 'Public Key Algorithm: ML-DSA' || die "$MLDSA_CERT is not an ML-DSA certificate"
    cat "$MLDSA_CERT" ${MLDSA_CHAIN:+"$MLDSA_CHAIN"} > "$SSL_DIR/server-mldsa.crt"
    install -m 0600 "$MLDSA_KEY" "$SSL_DIR/server-mldsa.key"
fi
if [[ -n "$ECDSA_CERT" ]]; then
    match_key "$ECDSA_CERT" "$ECDSA_KEY" || die "Fallback certificate and key do not match"
    cat "$ECDSA_CERT" ${ECDSA_CHAIN:+"$ECDSA_CHAIN"} > "$SSL_DIR/server-ecdsa.crt"
    install -m 0600 "$ECDSA_KEY" "$SSL_DIR/server-ecdsa.key"
fi
if [[ ! -f "$SSL_DIR/server-mldsa.crt" ]]; then
    echo "No certificates supplied; creating a private ML-DSA and ECDSA PKI in $SSL_DIR"
    args=(ca --out "$SSL_DIR" --dns "$SERVER_NAME")
    for a in "${ALIASES[@]}"; do args+=(--dns "$a"); done
    for i in "${IPS[@]}"; do args+=(--ip "$i"); done
    if [[ "$PROFILE" == cnsa2 ]]; then args+=(--server-alg ML-DSA-87 --ca-alg ML-DSA-87); fi
    bash "$SRC/pqc/make-pqc-certs.sh" "${args[@]}"
fi
if [[ "$PROFILE" == cnsa2 ]] && ! openssl x509 -in "$SSL_DIR/server-mldsa.crt" -noout -text | grep -q 'Public Key Algorithm: ML-DSA-87'; then
    echo "WARNING: the cnsa2 profile expects an ML-DSA-87 server certificate; $SSL_DIR/server-mldsa.crt uses"
    echo "         $(openssl x509 -in "$SSL_DIR/server-mldsa.crt" -noout -text | sed -n 's/.*Public Key Algorithm: //p' | head -1)."
    echo "         Remove $SSL_DIR/server-mldsa.* and re-run to issue an ML-DSA-87 certificate."
fi
if [[ "$PROFILE" != cnsa2 && ! -f "$SSL_DIR/server-ecdsa.crt" ]]; then
    die "The $PROFILE profile needs a fallback certificate for browsers: pass --ecdsa-cert/--ecdsa-key"
fi

case "$PROFILE" in
    hybrid)
        GROUPS_LIST="X25519MLKEM768:SecP384r1MLKEM1024:SecP256r1MLKEM768:X25519:secp384r1:secp256r1"
        CIPHERS="TLS_AES_256_GCM_SHA384:TLS_CHACHA20_POLY1305_SHA256:TLS_AES_128_GCM_SHA256" ;;
    pqc-kex)
        GROUPS_LIST="X25519MLKEM768:SecP384r1MLKEM1024:SecP256r1MLKEM768:MLKEM1024:MLKEM768"
        CIPHERS="TLS_AES_256_GCM_SHA384:TLS_CHACHA20_POLY1305_SHA256:TLS_AES_128_GCM_SHA256" ;;
    cnsa2)
        GROUPS_LIST="SecP384r1MLKEM1024:MLKEM1024"
        CIPHERS="TLS_AES_256_GCM_SHA384" ;;
esac

CERT_BLOCK="    # ML-DSA certificate: chosen for clients that offer ML-DSA signature algorithms
    SSLCertificateFile $SSL_DIR/server-mldsa.crt
    SSLCertificateKeyFile $SSL_DIR/server-mldsa.key"
if [[ "$PROFILE" != cnsa2 ]]; then
    CERT_BLOCK+="
    # Classical fallback certificate: chosen for clients without ML-DSA (most browsers today)
    SSLCertificateFile $SSL_DIR/server-ecdsa.crt
    SSLCertificateKeyFile $SSL_DIR/server-ecdsa.key"
fi
ALIAS_LINES=""
for a in "${ALIASES[@]}"; do ALIAS_LINES+="    ServerAlias $a"$'\n'; done
ALIAS_LINES="${ALIAS_LINES%$'\n'}"

step "Configuring Apache"
# Use mod_php with the prefork MPM.
a2dismod -q mpm_event mpm_worker >/dev/null 2>&1 || true
a2enmod -q mpm_prefork ssl headers rewrite >/dev/null
PHPMOD=$(ls /etc/apache2/mods-available/ | sed -n 's/^\(php[0-9.]*\)\.load$/\1/p' | sort -V | tail -1)
[[ -n "$PHPMOD" ]] && a2enmod -q "$PHPMOD" >/dev/null

TEMPLATE=$(cat "$SRC/apache/budgetapp.conf.in")
TEMPLATE=${TEMPLATE//@PROFILE@/$PROFILE}
TEMPLATE=${TEMPLATE//@SERVER_NAME@/$SERVER_NAME}
TEMPLATE=${TEMPLATE//@SERVER_ALIASES@/$ALIAS_LINES}
TEMPLATE=${TEMPLATE//@APP_DIR@/$APP_DIR}
TEMPLATE=${TEMPLATE//@CIPHERS@/$CIPHERS}
TEMPLATE=${TEMPLATE//@GROUPS@/$GROUPS_LIST}
TEMPLATE=${TEMPLATE//@CERT_BLOCK@/$CERT_BLOCK}
printf '%s\n' "$TEMPLATE" > /etc/apache2/sites-available/budgetapp.conf

# Global ServerName (silences AH00558) and hide version details.
printf 'ServerName %s\n' "$SERVER_NAME" > /etc/apache2/conf-available/servername.conf
a2enconf -q servername >/dev/null
sed -i -e 's/^ServerTokens .*/ServerTokens Prod/' -e 's/^ServerSignature .*/ServerSignature Off/' /etc/apache2/conf-available/security.conf
a2dissite -q 000-default default-ssl >/dev/null 2>&1 || true
a2ensite -q budgetapp >/dev/null
apache2ctl configtest
svc enable apache2
svc restart apache2

if $FIREWALL && command -v ufw >/dev/null 2>&1; then
    step "Firewall (ufw)"
    grep -q '^IPV6=yes' /etc/default/ufw || echo "WARNING: IPV6 is not 'yes' in /etc/default/ufw; IPv6 rules will not be applied"
    ufw allow 80/tcp comment 'budgetapp http redirect'
    ufw allow 443/tcp comment 'budgetapp https'
    ufw status | grep -q 'Status: active' || echo "Note: ufw is installed but not active; rules were added for when it is enabled."
fi

if [[ -n "$ADMIN_USER" ]]; then
    step "Creating application user $ADMIN_USER"
    runuser -u www-data -- env BUDGETAPP_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/create-user.php" "$ADMIN_USER" --role admin
fi

step "Verifying TLS handshakes"
sleep 1
probe() { # label address extra-openssl-args...
    local label=$1 addr=$2; shift 2
    local out
    out=$(echo | timeout 10 openssl s_client -connect "$addr" -servername "$SERVER_NAME" "$@" 2>&1 || true)
    local grp sig
    grp=$(sed -n 's/^Negotiated TLS1.3 group: //p' <<<"$out" | head -1)
    sig=$(sed -n 's/^Peer signature type: //p' <<<"$out" | head -1)
    if [[ -n "$grp" ]]; then
        printf '  %-34s group=%-20s signature=%s\n' "$label" "$grp" "$sig"
    else
        printf '  %-34s FAILED: %s\n' "$label" "$(grep -m1 -iE 'error|alert|refused' <<<"$out")"
    fi
}
ADDRS=(127.0.0.1:443)
if [[ -e /proc/net/if_inet6 ]]; then
    ADDRS+=('[::1]:443')
else
    echo "  IPv6 is not available on this host; skipping the [::1] check."
fi
for addr in "${ADDRS[@]}"; do
    if [[ "$PROFILE" == cnsa2 ]]; then
        # Stock OpenSSL clients do not offer ML-KEM-1024 unless asked, so request it explicitly.
        probe "CNSA 2.0 client $addr" "$addr" -groups "SecP384r1MLKEM1024:MLKEM1024" -sigalgs "mldsa87"
    else
        probe "PQC client $addr" "$addr" -sigalgs "mldsa87:mldsa65:mldsa44:ecdsa_secp384r1_sha384"
    fi
    [[ "$PROFILE" == cnsa2 ]] || probe "Browser-style client $addr" "$addr" -sigalgs "ecdsa_secp384r1_sha384:ecdsa_secp256r1_sha256:rsa_pss_rsae_sha256"
done
if command -v ss >/dev/null 2>&1; then
    echo "  Listening sockets:"
    ss -ltnH '( sport = :443 or sport = :80 )' | awk '{print "    " $4}'
fi

echo
echo "Done. Browse to https://$SERVER_NAME/"
if [[ -f "$SSL_DIR/ca-ecdsa.crt" ]]; then
    echo "Private CA certificates to import into clients:"
    echo "  $SSL_DIR/ca-ecdsa.crt (browsers)   $SSL_DIR/ca-mldsa.crt (ML-DSA capable clients)"
fi
[[ -n "$ADMIN_USER" ]] || echo "Create a login: sudo -u www-data php $APP_DIR/bin/create-user.php <username> --role admin"
echo "Sign in, set up Google Authenticator when asked, then add other users under Users."
