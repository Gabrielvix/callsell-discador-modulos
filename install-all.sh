#!/bin/bash
#
# Callsell — instala todos os módulos na ordem correta
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

log()  { echo -e "[\033[1;32mINFO\033[0m] $*"; }
die()  { echo -e "[\033[1;31mERR \033[0m] $*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "Execute como root."

MODULES=(
  user_permissions
  call_monitoring
  campaign_out
  dialer
  webphone_webrtc
)

for m in "${MODULES[@]}"; do
  [[ -x "$ROOT/$m/install.sh" ]] || chmod +x "$ROOT/$m/install.sh"
  log "===== Instalando $m ====="
  (cd "$ROOT/$m" && ./install.sh)
  echo
done

log "Instalação completa de todos os módulos Callsell."
