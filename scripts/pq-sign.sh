#!/usr/bin/env bash
# ML-DSA-65 signature of one file (HP-08), for callers that are not bash (scripts/build-update-feeds.mjs):
#   bash scripts/pq-sign.sh <private.pem> <file> <sig-out>      raw signature bytes (see scripts/lib/pqsig.sh)
set -euo pipefail
[ $# -eq 3 ] || { echo "usage: pq-sign.sh <private.pem> <file> <sig-out>" >&2; exit 2; }
# shellcheck source=lib/pqsig.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib/pqsig.sh"
pq_sign "$1" "$2" "$3"
