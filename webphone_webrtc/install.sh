#!/bin/bash
#
# Callsell — Webphone WebRTC no Agent Console
#
set -euo pipefail

VERSION="$(cat "$(dirname "$(readlink -f "$0" 2>/dev/null || echo "$0")")/VERSION" 2>/dev/null || echo '1.0.0')"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WWW_ROOT="${WWW_ROOT:-/var/www/html}"
BACKUP_ROOT="/var/backups/callsell-webphone-$(date +%Y%m%d%H%M%S)"
DEST="$WWW_ROOT/modules/agent_console"
SRC="$SCRIPT_DIR/modules/agent_console"

log()  { echo -e "[\033[1;32mINFO\033[0m] $*"; }
warn() { echo -e "[\033[1;33mWARN\033[0m] $*"; }
err()  { echo -e "[\033[1;31mERR \033[0m] $*" >&2; }
die()  { err "$*"; exit 1; }

require_root() { [[ $EUID -eq 0 ]] || die "Execute como root."; }
require_issabel() {
    [[ -d "$WWW_ROOT/modules" ]] || die "Issabel não encontrado em $WWW_ROOT"
    [[ -d "$SRC" ]] || die "Pacote incompleto: falta $SRC"
    [[ -f "$SRC/webphone/index.html" ]] || die "Build webphone ausente em $SRC/webphone"
}

backup_path() {
    local src="$1"
    local dst="$BACKUP_ROOT${src}"
    mkdir -p "$(dirname "$dst")"
    [[ -e "$src" ]] && /usr/bin/cp -a "$src" "$dst"
}

install_module() {
    log "Instalando agent_console + webphone..."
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

clear_cache() {
    find "$WWW_ROOT/templates_c" -type f -name '*agent*' -delete 2>/dev/null || true
    find "$WWW_ROOT/var/templates_c" -type f -name '*agent*' -delete 2>/dev/null || true
}

print_summary() {
    cat <<EOF

============================================================
 Callsell webphone_webrtc $VERSION — instalação concluída
============================================================
 Módulo....: $DEST
 Webphone..: $DEST/webphone/index.html
 Backup....: $BACKUP_ROOT

 Checklist:
  - Site em HTTPS
  - PJSIP WebSocket (WSS) liberado
  - Secret do ramal do agente ok
  - Abrir Agent Console e testar o softphone

============================================================
EOF
}

main() {
    echo "=== Callsell webphone_webrtc installer v${VERSION} ==="
    require_root
    require_issabel
    install_module
    clear_cache
    print_summary
}

main "$@"
