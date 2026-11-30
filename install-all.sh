#!/bin/bash
#
# Callsell — instalador opcional de TODOS os módulos
#
# Preferível na maioria dos clientes: instalar só o que for usar, pasta a pasta.
# Este script existe para laboratório / servidor espelho completo.
#
# Uso:
#   ./install-all.sh                         # pergunta confirmação
#   ./install-all.sh --yes                   # sem pergunta
#   ./install-all.sh --yes --with-cron --with-amd
#   ./install-all.sh --only campaign_out,dialer
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ASSUME_YES=0
CAMPAIGN_EXTRAS=()
ONLY=""

log()  { echo -e "[\033[1;32mINFO\033[0m] $*"; }
warn() { echo -e "[\033[1;33mWARN\033[0m] $*"; }
die()  { echo -e "[\033[1;31mERR \033[0m] $*" >&2; exit 1; }

ALL_MODULES=(
  user_permissions
  call_monitoring
  campaign_out
  reciclar
  dialer
  webphone_webrtc
)

usage() {
    cat <<EOF
Instala módulos Callsell. Por padrão pede confirmação.

  --yes                 não pergunta
  --only a,b,c          só esses módulos (ex: campaign_out,dialer)
  --with-cron           passa para campaign_out
  --with-amd            passa para campaign_out
  --all-extras          cron+amd no campaign_out
  -h, --help            ajuda

Instalação modular (recomendado):
  cd campaign_out && ./install.sh --with-cron
  cd ../dialer && ./install.sh
EOF
    exit 0
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --yes|-y) ASSUME_YES=1 ;;
        --only) ONLY="${2:-}"; shift ;;
        --with-cron|--with-amd|--all-extras) CAMPAIGN_EXTRAS+=("$1") ;;
        -h|--help) usage ;;
        *) die "Opção desconhecida: $1" ;;
    esac
    shift
done

[[ $EUID -eq 0 ]] || die "Execute como root."

MODULES=("${ALL_MODULES[@]}")
if [[ -n "$ONLY" ]]; then
    IFS=',' read -r -a MODULES <<< "$ONLY"
fi

echo "Módulos a instalar: ${MODULES[*]}"
echo "Extras campaign_out: ${CAMPAIGN_EXTRAS[*]:-(nenhum)}"
echo
if [[ "$ASSUME_YES" != 1 ]]; then
    read -r -p "Confirma? Isso altera arquivos do Issabel (com backup). [y/N] " ans
    [[ "${ans:-}" =~ ^[yY]$ ]] || die "Cancelado."
fi

for m in "${MODULES[@]}"; do
    m="$(echo "$m" | xargs)"
    [[ -n "$m" ]] || continue
    [[ -d "$ROOT/$m" ]] || die "Módulo não encontrado: $m"
    [[ -x "$ROOT/$m/install.sh" ]] || chmod +x "$ROOT/$m/install.sh"
    log "===== $m ====="
    if [[ "$m" == "campaign_out" && ${#CAMPAIGN_EXTRAS[@]} -gt 0 ]]; then
        (cd "$ROOT/$m" && ./install.sh "${CAMPAIGN_EXTRAS[@]}")
    else
        (cd "$ROOT/$m" && ./install.sh)
    fi
    echo
done

log "Concluído. Revise dialerd.conf, HTTPS/WSS e Context AMD se aplicável."
