#!/usr/bin/env bash
# SSH key exchange switch, shared by scripts/host-setup.sh and scripts/opennexus.sh. Source it.
# Default stays PQ-only (00-opennexus-hardening.conf: mlkem768x25519-sha256, sntrup761x25519-sha512). Allowing classic curve25519 is an
# explicit opt-in (`opennexus ssh kex classic-on`, host-setup --ssh-classic-kex), e.g. for Windows' built-in OpenSSH 9.5 (no PQ kex).
#
# IMPORTANT: sshd takes the FIRST value per keyword, and a "+list" is not merged with another file's value. So the opt-in drop-in must
# (a) sort BEFORE 00-opennexus-hardening.conf (hence the name 00-opennexus-classic-kex.conf: "c" < "h") and (b) carry the full explicit
# list (PQ first, classic appended), not "KexAlgorithms +...". Verified with `sshd -T -f`.
#
#   SSHKEX_DROPIN              path of the drop-in (default /etc/ssh/sshd_config.d/00-opennexus-classic-kex.conf)
#   sshkex_pq_list             prints the PQ kex names the installed OpenSSH knows (preference order), comma separated
#   sshkex_content             prints the drop-in content for "classic on"
#   sshkex_effective [sshd-T-output]  (sshd binary: $SSHKEX_SSHD, for tests) prints the effective kexalgorithms value (needs root without argument); returns 1 if unknown
#   sshkex_has_classic <list>  returns 0 if the comma list contains a non-PQ algorithm (curve25519, ecdh, dh)

SSHKEX_DROPIN="${SSHKEX_DROPIN:-/etc/ssh/sshd_config.d/00-opennexus-classic-kex.conf}"
SSHKEX_PQ_NAMES=(mlkem768x25519-sha256 sntrup761x25519-sha512 sntrup761x25519-sha512@openssh.com)
SSHKEX_CLASSIC_NAMES=(curve25519-sha256 curve25519-sha256@libssh.org)

sshkex_pq_list() {
  local have_list n out=""
  if command -v ssh >/dev/null 2>&1; then have_list="$(ssh -Q kex 2>/dev/null || true)"; else have_list="$(printf '%s\n' "${SSHKEX_PQ_NAMES[@]}")"; fi
  for n in "${SSHKEX_PQ_NAMES[@]}"; do if grep -qxF "$n" <<<"$have_list"; then out="${out:+$out,}$n"; fi; done
  printf '%s' "$out"
}

sshkex_content() {
  local pq classic
  pq="$(sshkex_pq_list)"; classic="$(IFS=,; printf '%s' "${SSHKEX_CLASSIC_NAMES[*]}")"
  cat <<EOT
# Von opennexus (scripts/lib/sshkex.sh) erzeugt: klassischer Kex (curve25519) zusaetzlich ERLAUBT, PQ-Hybride bleiben zuerst.
# Noetig fuer Clients ohne PQ-Kex (z. B. Windows' eingebautes OpenSSH 9.5). Wieder PQ-only: sudo opennexus ssh kex classic-off
# Muss VOR 00-opennexus-hardening.conf stehen (sshd nimmt je Schluesselwort den ersten Treffer): Dateiname nicht aendern.
KexAlgorithms ${pq:+$pq,}$classic
EOT
}

sshkex_effective() {
  local out="${1:-}"
  if [ -z "$out" ]; then
    [ -x "${SSHKEX_SSHD:-/usr/sbin/sshd}" ] || return 1
    out="$("${SSHKEX_SSHD:-/usr/sbin/sshd}" -T 2>/dev/null)" || return 1
  fi
  out="$(sed -n 's/^kexalgorithms //p' <<<"$out" | head -1)"
  [ -n "$out" ] || return 1
  printf '%s' "$out"
}

sshkex_has_classic() {
  local a _a
  IFS=, read -r -a _a <<<"$1"
  for a in "${_a[@]}"; do
    case "$a" in mlkem*|sntrup*|'') ;; *) return 0 ;; esac
  done
  return 1
}
