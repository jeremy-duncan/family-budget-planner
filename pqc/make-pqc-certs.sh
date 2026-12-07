#!/usr/bin/env bash
# Create post-quantum (ML-DSA) and classical fallback (ECDSA P-384) TLS certificates
# for the Family Budget Planner, using OpenSSL 3.5 or later (Ubuntu 26.04 ships 3.5.5).
#
# Modes:
#   ca   Create your own private PKI: an ML-DSA root CA and an ECDSA P-384 root CA,
#        then issue an ML-DSA server certificate and an ECDSA server certificate.
#   csr  Create server keys and CSRs only (ML-DSA and ECDSA) to submit to your own CA.
#
# Usage:
#   sudo ./make-pqc-certs.sh ca  --dns budget.example.com [--dns alt.example.com] [--ip 192.0.2.10] [--ip 2001:db8::10]
#                                [--out /etc/ssl/budgetapp] [--server-alg ML-DSA-65] [--ca-alg ML-DSA-87] [--days 397]
#   sudo ./make-pqc-certs.sh csr --dns budget.example.com [--ip ...] [--out DIR] [--server-alg ML-DSA-65]
#
# Existing CA keys in --out are reused, so re-running "ca" renews only the server certificates.

set -euo pipefail

MODE="${1:-}"
[[ "$MODE" == "ca" || "$MODE" == "csr" ]] || { sed -n '2,20p' "$0"; exit 2; }
shift

OUT=/etc/ssl/budgetapp
SERVER_ALG=ML-DSA-65
CA_ALG=ML-DSA-87
DAYS=397
CA_DAYS=3650
ORG="Family Budget Planner"
DNS=()
IPS=()

while [[ $# -gt 0 ]]; do
    case "$1" in
        --dns) DNS+=("$2"); shift 2 ;;
        --ip) IPS+=("$2"); shift 2 ;;
        --out) OUT="$2"; shift 2 ;;
        --server-alg) SERVER_ALG="$2"; shift 2 ;;
        --ca-alg) CA_ALG="$2"; shift 2 ;;
        --days) DAYS="$2"; shift 2 ;;
        --org) ORG="$2"; shift 2 ;;
        *) echo "Unknown option: $1" >&2; exit 2 ;;
    esac
done

[[ ${#DNS[@]} -gt 0 ]] || { echo "At least one --dns name is required." >&2; exit 2; }
for a in "$SERVER_ALG" "$CA_ALG"; do
    [[ "$a" =~ ^ML-DSA-(44|65|87)$ ]] || { echo "Algorithm must be ML-DSA-44, ML-DSA-65 or ML-DSA-87 (got $a)." >&2; exit 2; }
done

# OpenSSL 3.5+ is required for ML-DSA.
ver=$(openssl version | awk '{print $2}')
major=${ver%%.*}; rest=${ver#*.}; minor=${rest%%.*}
if (( major < 3 || (major == 3 && minor < 5) )); then
    echo "OpenSSL $ver found; ML-DSA needs OpenSSL 3.5 or later." >&2
    exit 1
fi

umask 077
install -d -m 0750 "$OUT"
cd "$OUT"

CN="${DNS[0]}"
SAN=""
for d in "${DNS[@]}"; do SAN+="DNS:$d,"; done
for i in "${IPS[@]}"; do SAN+="IP:$i,"; done
SAN="${SAN%,}"

cat > server-ext.cnf <<EOF
basicConstraints = critical, CA:FALSE
keyUsage = critical, digitalSignature
extendedKeyUsage = serverAuth
subjectAltName = $SAN
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid
EOF

# Server keys (kept if they already exist so pinned keys survive renewal; delete them to rotate).
[[ -f server-mldsa.key ]] || openssl genpkey -algorithm "$SERVER_ALG" -out server-mldsa.key
[[ -f server-ecdsa.key ]] || openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-384 -out server-ecdsa.key

openssl req -new -key server-mldsa.key -subj "/O=$ORG/CN=$CN" -addext "subjectAltName=$SAN" -out server-mldsa.csr
openssl req -new -key server-ecdsa.key -subj "/O=$ORG/CN=$CN" -addext "subjectAltName=$SAN" -sha384 -out server-ecdsa.csr

if [[ "$MODE" == "csr" ]]; then
    chmod 0644 server-mldsa.csr server-ecdsa.csr
    echo "Created in $OUT:"
    echo "  server-mldsa.key / server-mldsa.csr  ($SERVER_ALG)"
    echo "  server-ecdsa.key / server-ecdsa.csr  (ECDSA P-384)"
    echo "Have your CA sign both CSRs (serverAuth, SAN: $SAN), then run install.sh with"
    echo "  --mldsa-cert <signed ML-DSA cert> --mldsa-chain <CA chain> --ecdsa-cert <signed ECDSA cert> --ecdsa-chain <CA chain>"
    exit 0
fi

# Private root CAs (created once, reused on later runs).
if [[ ! -f ca-mldsa.key ]]; then
    openssl genpkey -algorithm "$CA_ALG" -out ca-mldsa.key
    openssl req -x509 -new -key ca-mldsa.key -subj "/O=$ORG/CN=$ORG PQC Root CA ($CA_ALG)" -days "$CA_DAYS" \
        -addext "basicConstraints=critical,CA:TRUE,pathlen:0" -addext "keyUsage=critical,keyCertSign,cRLSign" \
        -addext "subjectKeyIdentifier=hash" -out ca-mldsa.crt
fi
if [[ ! -f ca-ecdsa.key ]]; then
    openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-384 -out ca-ecdsa.key
    openssl req -x509 -new -key ca-ecdsa.key -sha384 -subj "/O=$ORG/CN=$ORG Root CA (ECDSA P-384)" -days "$CA_DAYS" \
        -addext "basicConstraints=critical,CA:TRUE,pathlen:0" -addext "keyUsage=critical,keyCertSign,cRLSign" \
        -addext "subjectKeyIdentifier=hash" -out ca-ecdsa.crt
fi

openssl x509 -req -in server-mldsa.csr -CA ca-mldsa.crt -CAkey ca-mldsa.key -CAcreateserial \
    -days "$DAYS" -extfile server-ext.cnf -out server-mldsa.crt
openssl x509 -req -in server-ecdsa.csr -CA ca-ecdsa.crt -CAkey ca-ecdsa.key -CAcreateserial \
    -days "$DAYS" -sha384 -extfile server-ext.cnf -out server-ecdsa.crt

openssl verify -CAfile ca-mldsa.crt server-mldsa.crt
openssl verify -CAfile ca-ecdsa.crt server-ecdsa.crt

cp ca-mldsa.crt chain-mldsa.crt
cp ca-ecdsa.crt chain-ecdsa.crt
chmod 0644 ./*.crt ./*.csr
chmod 0600 ./*.key

echo
echo "Created in $OUT:"
echo "  ca-mldsa.crt      $CA_ALG root CA      (import into clients that support ML-DSA)"
echo "  ca-ecdsa.crt      ECDSA P-384 root CA  (import into browsers and other clients)"
echo "  server-mldsa.crt  $SERVER_ALG server certificate"
echo "  server-ecdsa.crt  ECDSA P-384 server certificate"
echo "Keep ca-*.key offline or in a protected location after issuing certificates."
