#!/usr/bin/env bash
# ML-DSA-65 signatures for build and release scripts (HP-08). Source it. Pure ML-DSA-65, empty context, over the raw bytes of a file:
# the same signature as `openssl pkeyutl -sign -rawin` (OpenSSL >= 3.5) and as components/nexusd/internal/pqsig. On machines with an
# older OpenSSL (CI runners: Ubuntu 24.04 has 3.0) the Go tool components/nexusd/cmd/nexus-pqsign is used instead (needs Go 1.27).
#
#   pq_sign   <private.pem> <file> <sig-out>
#   pq_verify <public.pem>  <file> <sig>       returns 1 if invalid
#   pq_pub    <private.pem>                    prints the SPKI PEM
#   pq_split_keyset <keyset.pem> <ed-out> <pq-out>   splits a key file (Ed25519 [+ ML-DSA-65] PEM blocks); returns 2 without ML-DSA block
#
# Signature files are named <file>.mldsa.sig next to the Ed25519 <file>.sig.

_PQ_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

_pq_openssl_ok() { openssl list -signature-algorithms 2>/dev/null | grep -qi 'ML-DSA-65'; }

_pq_go() { ( cd "$_PQ_ROOT/components/nexusd" && GOTOOLCHAIN=local CGO_ENABLED=0 go run ./cmd/nexus-pqsign "$@" ); }

_pq_abs() { case "$1" in /*) printf '%s' "$1" ;; *) printf '%s/%s' "$PWD" "$1" ;; esac; }

pq_sign() {
  if _pq_openssl_ok; then openssl pkeyutl -sign -inkey "$1" -rawin -in "$2" -out "$3"
  else _pq_go sign "$(_pq_abs "$1")" "$(_pq_abs "$2")" "$(_pq_abs "$3")"; fi
}

pq_verify() {
  if _pq_openssl_ok; then openssl pkeyutl -verify -pubin -inkey "$1" -rawin -in "$2" -sigfile "$3" >/dev/null 2>&1
  else _pq_go verify "$(_pq_abs "$1")" "$(_pq_abs "$2")" "$(_pq_abs "$3")" 2>/dev/null; fi
}

pq_pub() {
  if _pq_openssl_ok; then openssl pkey -in "$1" -pubout
  else _pq_go pub "$(_pq_abs "$1")"; fi
}

# The ML-DSA-65 block is recognised by its DER prefix (OID 2.16.840.1.101.3.4.3.18); everything else must be exactly one Ed25519 block.
pq_split_keyset() {
  local in="$1" ed="$2" pq="$3"
  : >"$ed"; : >"$pq"
  awk -v ed="$ed" -v pq="$pq" '
    /^-----BEGIN PUBLIC KEY-----$/ { buf = $0 "\n"; inblk = 1; first = ""; next }
    inblk && /^-----END PUBLIC KEY-----$/ { buf = buf $0 "\n"; out = (first ~ /^MIIHsjALBglghkgBZQMEAxIDggehA/) ? pq : ed; printf "%s", buf >> out; inblk = 0; next }
    inblk { if (first == "") first = $0; buf = buf $0 "\n"; next }
    /^[[:space:]]*$/ { next }
    { exit 3 }
  ' "$in" || return 1
  [ "$(grep -c 'BEGIN PUBLIC KEY' "$ed")" = 1 ] || return 1
  [ "$(grep -c 'BEGIN PUBLIC KEY' "$pq")" -le 1 ] || return 1
  [ -s "$pq" ] || return 2
  return 0
}
