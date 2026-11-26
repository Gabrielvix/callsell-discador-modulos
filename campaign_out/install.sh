#!/bin/bash
#
# Callsell — Campanha de saída (campaign_out)
#
set -euo pipefail

VERSION="$(cat "$(dirname "$(readlink -f "$0" 2>/dev/null || echo "$0")")/VERSION" 2>/dev/null || echo '1.0.0')"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WWW_ROOT="${WWW_ROOT:-/var/www/html}"
BACKUP_ROOT="/var/backups/callsell-campaign-out-$(date +%Y%m%d%H%M%S)"
DEST="$WWW_ROOT/modules/campaign_out"
SRC="$SCRIPT_DIR/modules/campaign_out"

log()  { echo -e "[\033[1;32mINFO\033[0m] $*"; }
warn() { echo -e "[\033[1;33mWARN\033[0m] $*"; }
err()  { echo -e "[\033[1;31mERR \033[0m] $*" >&2; }
die()  { err "$*"; exit 1; }

require_root() { [[ $EUID -eq 0 ]] || die "Execute como root."; }
require_issabel() {
    [[ -d "$WWW_ROOT/modules" ]] || die "Issabel não encontrado em $WWW_ROOT"
    [[ -d "$SRC" ]] || die "Pacote incompleto: falta $SRC"
}

backup_path() {
    local src="$1"
    local dst="$BACKUP_ROOT${src}"
    mkdir -p "$(dirname "$dst")"
    [[ -e "$src" ]] && /usr/bin/cp -a "$src" "$dst"
}

install_module() {
    log "Instalando módulo campaign_out..."
    mkdir -p "$BACKUP_ROOT"
    if [[ -d "$DEST" ]]; then
        backup_path "$DEST"
        rm -rf "$DEST"
    fi
    /usr/bin/cp -a "$SRC" "$DEST"
    mkdir -p "$DEST/tmp/uploads"
    chown -R asterisk:asterisk "$DEST"
    find "$DEST" -type d -exec chmod 755 {} \;
    find "$DEST" -type f -exec chmod 644 {} \;
    chmod 750 "$DEST/tmp" "$DEST/tmp/uploads"
    chown -R asterisk:asterisk "$DEST/tmp"
    [[ -f "$DEST/bin/campaign_agent_guard.php" ]] && chmod 755 "$DEST/bin/campaign_agent_guard.php"
    [[ -f "$DEST/bin/campaign_agent_guard_trigger.php" ]] && chmod 755 "$DEST/bin/campaign_agent_guard_trigger.php"
}

ensure_cron() {
    local line='* * * * * /usr/bin/php /var/www/html/modules/campaign_out/bin/campaign_agent_guard.php >/dev/null 2>&1'
    if crontab -l 2>/dev/null | grep -q 'campaign_agent_guard.php'; then
        log "Cron do agent guard já existe"
        return
    fi
    warn "Adicione no crontab (root):"
    echo "  $line"
}

print_summary() {
    cat <<EOF

============================================================
 Callsell campaign_out $VERSION — instalação concluída
============================================================
 Módulo....: $DEST
 Backup....: $BACKUP_ROOT

 Próximos passos:
  1) Instale também ../dialer (retry/pausa autodial)
  2) Instale ../webphone_webrtc se quiser o console completo
  3) Configure o cron do agent guard (se ainda não existir)
  4) Schema de tabulação é criado ao abrir o módulo / agente

============================================================
EOF
}

main() {
    echo "=== Callsell campaign_out installer v${VERSION} ==="
    require_root
    require_issabel
    install_module
    ensure_cron
    print_summary
}

main "$@"
