#!/usr/bin/env bash
# Install record of a host that scripts/install.sh set up (read by nexusd for system.update.apply in installer mode,
# contracts/nexusd-ops.md "Systemupdate im Installer-Modus"). Sourced by host-setup.sh; no side effects on source.
#
# install_record_render <repo_dir> <login_origin> <approval_listen> <approval_origin> [install_root]
#   prints /etc/opennexus/install.conf (KEY=VALUE, validated, NO secrets: no token path, no e-mail) and returns 0;
#   returns 1 (prints nothing) when this is not an installer-managed host (release not under <install_root>/releases,
#   login origin not https://panel.<domain>[:port], repo placeholders not set).
# install_record_pubkey <repo_dir>
#   prints the release verification key embedded in the sibling install.sh (the key install.sh itself verifies with); returns 1 if absent/malformed.

install_record_render() {
  local repo="$1" login="$2" alisten="$3" aorigin="$4" root="${5:-/opt/opennexus-os}"
  local real inst org gh domain port ingress
  real="$(cd "$repo" 2>/dev/null && pwd -P)" || return 1
  [ "$(dirname "$real")" = "$root/releases" ] || return 1
  inst="$real/scripts/install.sh"
  [ -f "$inst" ] || return 1
  org="$(sed -n 's/^GH_ORG="\([^"]*\)"$/\1/p' "$inst" | head -1)"
  gh="$(sed -n 's/^GH_REPO="\([^"]*\)"$/\1/p' "$inst" | head -1)"
  [[ "$org" =~ ^[A-Za-z0-9._-]{1,100}$ && "$gh" =~ ^[A-Za-z0-9._-]{1,100}$ ]] || return 1
  case "$org$gh" in *TODO*|*..*) return 1 ;; esac
  [[ "$login" =~ ^https://panel\.([a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+)(:([0-9]{4,5}))?$ ]] || return 1
  domain="${BASH_REMATCH[1]}"; port="${BASH_REMATCH[6]}"
  ingress=tunnel; [ -z "$port" ] || ingress=direct
  printf '%s\n' "# Written by scripts/host-setup.sh (run by scripts/install.sh). What nexusd re-runs the installer with for" \
    "# system.update.apply. Root-owned, no secrets. Edit only together with the matching install.sh options." \
    "DOMAIN=$domain" "INGRESS=$ingress"
  [ -z "$port" ] || printf 'PANEL_PORT=%s\n' "$port"
  [ -z "$alisten" ] || printf 'APPROVAL_LISTEN=%s\nAPPROVAL_ORIGIN=%s\n' "$alisten" "$aorigin"
  printf 'RELEASE_BASE=https://github.com/%s/%s/releases/download\n' "$org" "$gh"
}

# install_record_pqpubkey <repo_dir>
#   prints the ML-DSA-65 release key (SPKI PEM) embedded in the sibling install.sh (RELEASE_PQ_PUBKEY, HP-08); returns 1 if absent
#   (classical release key only) and 2 if present but malformed.
install_record_pqpubkey() {
  local key
  key="$(sed -n 's/^RELEASE_PQ_PUBKEY="\([^"]*\)"$/\1/p' "$1/scripts/install.sh" 2>/dev/null | head -1)"
  [ -n "$key" ] || return 1
  [[ "$key" =~ ^MIIHsjALBglghkgBZQMEAxIDggehA[A-Za-z0-9+/]{2603}$ ]] || return 2
  printf -- '-----BEGIN PUBLIC KEY-----\n%s\n-----END PUBLIC KEY-----\n' "$(fold -w 64 <<<"$key")"
}

install_record_pubkey() {
  local key
  key="$(sed -n 's/^RELEASE_PUBKEY="\([^"]*\)"$/\1/p' "$1/scripts/install.sh" 2>/dev/null | head -1)"
  [[ "$key" =~ ^ssh-ed25519\ AAAAC3NzaC1lZDI1NTE5[A-Za-z0-9+/]{48}$ ]] || return 1
  printf '%s\n' "$key"
}
