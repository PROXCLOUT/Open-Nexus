#!/usr/bin/env bash
# Signed calls to the local nexusd from a root shell (used by scripts/install-panel.sh and scripts/update-panel.sh).
# Source it; it defines nexusd_call. It speaks the same protocol as the control plane (contracts/nexusd-ops.md):
#   POST /v1/ops over the unix socket, Ed25519 signature over  timestamp "\n" actor "\n" "node:" id "\n" body
# with the client key of the control plane (the key nexusd trusts: host-setup.sh --trust-key).
#
#   NEXUSD_SOCK   socket (default /run/nexusd/nexusd.sock)
#   NEXUSD_KEY    PKCS#8 PEM private key (default /etc/opennexus-cp/nexusd-client.key)
#   NEXUSD_PQ_KEY ML-DSA-65 private key (default /etc/opennexus-cp/nexusd-client-mldsa.key, used if present): second signature
#                 X-Nexus-Signature-PQ over the same bytes (HP-08; nexusd requires it once trusted-keys.pem holds the key)
#   nexusd_call <op> [<args-json>] [<request-id>]   prints the "result" object; returns 1 and prints the error code on failure
#
# The key never leaves the file; the signature is made by openssl. No shell string ever contains a secret.

NEXUSD_SOCK="${NEXUSD_SOCK:-/run/nexusd/nexusd.sock}"
NEXUSD_KEY="${NEXUSD_KEY:-/etc/opennexus-cp/nexusd-client.key}"
NEXUSD_PQ_KEY="${NEXUSD_PQ_KEY:-/etc/opennexus-cp/nexusd-client-mldsa.key}"
NEXUSD_ACTOR="${NEXUSD_ACTOR:-system:install-panel}"
_NEXUSD_NODE=""

# _nx_post <body-file> <node-id|"">  -> response body on stdout
_nx_post() {
  local body="$1" node="$2" ts msg sig pqsig=""
  ts="$(date +%s)"
  msg="$(mktemp)"
  {
    printf '%s\n%s\n' "$ts" "$NEXUSD_ACTOR"
    [ -z "$node" ] || printf 'node:%s\n' "$node"
    cat "$body"
  } >"$msg"
  sig="$(openssl pkeyutl -sign -inkey "$NEXUSD_KEY" -rawin -in "$msg" | base64 -w0)"
  if [ -f "$NEXUSD_PQ_KEY" ]; then
    pqsig="$(openssl pkeyutl -sign -inkey "$NEXUSD_PQ_KEY" -rawin -in "$msg" | base64 -w0)" || { rm -f "$msg"; echo "ML-DSA-65-Signatur fehlgeschlagen ($NEXUSD_PQ_KEY)" >&2; return 1; }
  fi
  rm -f "$msg"
  local -a hdr=(-H 'Content-Type: application/json' -H "X-Nexus-Timestamp: $ts" -H "X-Nexus-Actor: $NEXUSD_ACTOR" -H "X-Nexus-Signature: $sig")
  [ -z "$pqsig" ] || hdr+=(-H "X-Nexus-Signature-PQ: $pqsig")
  [ -z "$node" ] || hdr+=(-H "X-Nexus-Node: $node")
  curl -sS --max-time 900 --unix-socket "$NEXUSD_SOCK" "${hdr[@]}" --data-binary @"$body" http://localhost/v1/ops
}

nexusd_call() {
  local op="$1" args="${2:-}" rid="${3:-}" body resp
  [ -n "$args" ] || args='{}'
  [ -n "$rid" ] || rid="install-$(date +%s)-$RANDOM"
  if [ -z "$_NEXUSD_NODE" ]; then
    body="$(mktemp)"
    printf '{"requestId":"%s","op":"node.info","args":{},"approval":null}' "info-$RANDOM$RANDOM" >"$body"
    resp="$(_nx_post "$body" "")" || { rm -f "$body"; echo "nexusd antwortet nicht ($NEXUSD_SOCK)" >&2; return 1; }
    rm -f "$body"
    _NEXUSD_NODE="$(jq -er '.result.nodeId' <<<"$resp" 2>/dev/null)" || { echo "node.info: keine nodeId ($(jq -r '.error.code // "?"' <<<"$resp" 2>/dev/null))" >&2; return 1; }
  fi
  body="$(mktemp)"
  jq -cn --arg rid "$rid" --arg op "$op" --argjson args "$args" '{requestId: $rid, op: $op, args: $args, approval: null}' >"$body"
  resp="$(_nx_post "$body" "$_NEXUSD_NODE")" || { rm -f "$body"; echo "nexusd antwortet nicht ($NEXUSD_SOCK)" >&2; return 1; }
  rm -f "$body"
  if [ "$(jq -r '.ok' <<<"$resp" 2>/dev/null)" != "true" ]; then
    echo "nexusd $op: $(jq -r '(.error.code // "unbekannt") + ": " + (.error.message // "")' <<<"$resp" 2>/dev/null || echo "$resp")" >&2
    return 1
  fi
  jq -c '.result // {}' <<<"$resp"
}
