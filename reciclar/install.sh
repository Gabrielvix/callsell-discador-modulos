#!/bin/bash
#
# Callsell — Reciclar (tabulação / reciclagem de campanha de saída)
#
# App em /reciclar, aberto pelo ícone de reciclagem em campaign_out.
# Módulo independente: instale só se o cliente for usar.
#
# Dependência: modules/campaign_out (paloSantoCallDisposition).
#   Recomenda-se: ../campaign_out/install.sh antes deste.
#
# Uso:
#   ./install.sh
#
set -euo pipefail

VERSION="$(cat "$(dirname "$(readlink -f "$0" 2>/dev/null || echo "$0")")/VERSION" 2>/dev/null || echo '1.0.0')"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WWW_ROOT="${WWW_ROOT:-/var/www/html}"
BACKUP_ROOT="/var/backups/callsell-reciclar-$(date +%Y%m%d%H%M%S)"
DEST="$WWW_ROOT/reciclar"
SRC="$SCRIPT_DIR/www"

log()  { echo -e "[\033[1;32mINFO\033[0m] $*"; }
warn() { echo -e "[\033[1;33mWARN\033[0m] $*"; }
err()  { echo -e "[\033[1;31mERR \033[0m] $*" >&2; }
die()  { err "$*"; exit 1; }

require_root() { [[ $EUID -eq 0 ]] || die "Execute como root."; }
require_issabel() {
    [[ -d "$WWW_ROOT" ]] || die "WWW_ROOT inválido: $WWW_ROOT"
    [[ -d "$SRC" ]] || die "Pacote incompleto: falta $SRC"
    if [[ ! -f "$WWW_ROOT/modules/campaign_out/libs/paloSantoCallDisposition.class.php" ]]; then
        warn "campaign_out ainda não encontrado em $WWW_ROOT/modules/campaign_out"
        warn "O Reciclar usa paloSantoCallDisposition — instale ../campaign_out antes de usar."
    fi
}

backup_path() {
    local src="$1"
    local dst="$BACKUP_ROOT${src}"
    mkdir -p "$(dirname "$dst")"
    [[ -e "$src" ]] && /usr/bin/cp -a "$src" "$dst"
}

install_app() {
    log "Instalando app Reciclar em $DEST..."
    mkdir -p "$BACKUP_ROOT"
    if [[ -d "$DEST" ]]; then
        backup_path "$DEST"
        rm -rf "$DEST"
    fi
    /usr/bin/cp -a "$SRC" "$DEST"
    chown -R asterisk:asterisk "$DEST"
    find "$DEST" -type d -exec chmod 755 {} \;
    find "$DEST" -type f -exec chmod 644 {} \;
}

print_summary() {
    cat <<EOF

============================================================
 Callsell reciclar $VERSION — instalação concluída
============================================================
 App.......: $DEST
 URL.......: /reciclar/index.php?id_campaign=<ID>&recycle=yes
 Backup....: $BACKUP_ROOT

 Requisitos:
  - Sessão Issabel (login no painel)
  - Módulo campaign_out instalado (tabulação)
  - /etc/issabel.conf com mysqlrootpwd (conexao.php)

 Acesse pela lista de campanhas (ícone reciclar) ou pela URL acima.

============================================================
EOF
}

main() {
    echo "=== Callsell reciclar installer v${VERSION} ==="
    require_root
    require_issabel
    install_app
    print_summary
}

main "$@"
