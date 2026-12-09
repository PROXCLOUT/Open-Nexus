#!/usr/bin/env bash
# HP-08: scripts/lib/pqsig.sh signs and verifies ML-DSA-65 with OpenSSL (>= 3.5) and, without it, with the Go tool; both are
# interchangeable (a signature of one verifies with the other). Also the key set split (Ed25519 + ML-DSA-65 in one PEM file).
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=../lib/pqsig.sh
. "$HERE/../lib/pqsig.sh"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
pass=0; failn=0
ok() { echo "  ok   $1"; pass=$((pass + 1)); }
fail() { echo "  FAIL $1"; failn=$((failn + 1)); }

_pq_openssl_ok || { echo "SKIP: openssl ohne ML-DSA-65"; exit 0; }
openssl genpkey -provparam ml-dsa.output_formats=seed-only -algorithm ML-DSA-65 -out "$T/k.pem" 2>/dev/null
openssl genpkey -algorithm ed25519 -out "$T/ed.pem"
printf 'abc  SHA256SUMS\n' >"$T/m"
pq_pub "$T/k.pem" >"$T/p.pem"

pq_sign "$T/k.pem" "$T/m" "$T/s1" && ok "OpenSSL signiert" || fail "OpenSSL signiert"
_pq_openssl_ok() { return 1; }   # from here on the Go tool
pq_verify "$T/p.pem" "$T/m" "$T/s1" && ok "Go-Werkzeug prueft OpenSSL-Signatur" || fail "Go-Werkzeug prueft OpenSSL-Signatur"
pq_sign "$T/k.pem" "$T/m" "$T/s2" && ok "Go-Werkzeug signiert" || fail "Go-Werkzeug signiert"
[ "$(pq_pub "$T/k.pem")" = "$(cat "$T/p.pem")" ] && ok "Go-Werkzeug: gleicher oeffentlicher Schluessel" || fail "pub verschieden"
printf 'x' >>"$T/m"
pq_verify "$T/p.pem" "$T/m" "$T/s2" && fail "Go: veraenderte Datei gilt" || ok "Go: veraenderte Datei abgelehnt"
unset -f _pq_openssl_ok
. "$HERE/../lib/pqsig.sh"
printf 'abc  SHA256SUMS\n' >"$T/m"
pq_verify "$T/p.pem" "$T/m" "$T/s2" && ok "OpenSSL prueft Go-Signatur" || fail "OpenSSL prueft Go-Signatur"

openssl pkey -in "$T/ed.pem" -pubout >"$T/set.pem"; cat "$T/p.pem" >>"$T/set.pem"
pq_split_keyset "$T/set.pem" "$T/e.out" "$T/q.out" && cmp -s "$T/q.out" "$T/p.pem" && [ "$(grep -c BEGIN "$T/e.out")" = 1 ] && ok "Schluesselsatz geteilt" || fail "Schluesselsatz geteilt"
openssl pkey -in "$T/ed.pem" -pubout >"$T/ed.pub"
rc=0; pq_split_keyset "$T/ed.pub" "$T/e.out" "$T/q.out" || rc=$?
[ "$rc" = 2 ] && ok "nur Ed25519: rc 2" || fail "nur Ed25519: rc $rc"
{ cat "$T/set.pem"; echo junk; } >"$T/bad.pem"
pq_split_keyset "$T/bad.pem" "$T/e.out" "$T/q.out" && fail "Text nach den Bloecken angenommen" || ok "Text nach den Bloecken abgelehnt"

echo; [ "$failn" = 0 ] && echo "ALLE $pass PRUEFUNGEN GRUEN" || { echo "$failn FEHLER"; exit 1; }
