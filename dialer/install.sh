#!/bin/bash
#
# Callsell — ajustes do discador (/opt/issabel/dialer)
#
set -euo pipefail

VERSION="$(cat "$(dirname "$(readlink -f "$0" 2>/dev/null || echo "$0")")/VERSION" 2>/dev/null || echo '1.0.0')"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DIALER_DIR="${DIALER_DIR:-/opt/issabel/dialer}"
SRC="$SCRIPT_DIR/files"
BACKUP_ROOT="/var/backups/callsell-dialer-$(date +%Y%m%d%H%M%S)"

log()  { echo -e "[\033[1;32mINFO\033[0m] $*"; }
warn() { echo -e "[\033[1;33mWARN\033[0m] $*"; }
err()  { echo -e "[\033[1;31mERR \033[0m] $*" >&2; }
die()  { err "$*"; exit 1; }

require_root() { [[ $EUID -eq 0 ]] || die "Execute como root."; }
require_src() {
    [[ -d "$SRC" ]] || die "Pacote incompleto: falta $SRC"
    [[ -d "$DIALER_DIR" ]] || die "Dialer não encontrado em $DIALER_DIR"
}

install_files() {
    log "Backup de $DIALER_DIR → $BACKUP_ROOT"
    mkdir -p "$BACKUP_ROOT"
    /usr/bin/cp -a "$DIALER_DIR" "$BACKUP_ROOT/dialer"

    local preserve_conf=""
    if [[ -f "$DIALER_DIR/dialerd.conf" ]]; then
        preserve_conf="$(mktemp)"
        /usr/bin/cp -a "$DIALER_DIR/dialerd.conf" "$preserve_conf"
    fi

    log "Copiando fontes do discador..."
    # Não apaga o diretório inteiro (pid/log locais); sobrescreve arquivos do pacote
    local f
    for f in "$SRC"/*; do
        local base
        base="$(basename "$f")"
        [[ "$base" == "dialerd.conf" ]] && continue
        [[ "$base" == "dialerd.conf.example" ]] && continue
        if [[ -d "$f" ]]; then
            rm -rf "$DIALER_DIR/$base"
            /usr/bin/cp -a "$f" "$DIALER_DIR/$base"
        else
            /usr/bin/cp -a "$f" "$DIALER_DIR/$base"
        fi
    done

    if [[ -n "$preserve_conf" && -f "$preserve_conf" ]]; then
        log "Preservando dialerd.conf local"
        /usr/bin/cp -a "$preserve_conf" "$DIALER_DIR/dialerd.conf"
        rm -f "$preserve_conf"
    elif [[ -f "$SRC/dialerd.conf.example" && ! -f "$DIALER_DIR/dialerd.conf" ]]; then
        /usr/bin/cp -a "$SRC/dialerd.conf.example" "$DIALER_DIR/dialerd.conf"
        warn "Criado dialerd.conf a partir do example — revise credenciais"
    fi

    chown -R asterisk:asterisk "$DIALER_DIR"
    [[ -f "$DIALER_DIR/dialerd" ]] && chmod 755 "$DIALER_DIR/dialerd"
    find "$DIALER_DIR" -type f -name '*.php' -exec chmod 644 {} \;
}

restart_dialer() {
    log "Reiniciando discador..."
    if systemctl restart issabel-callcenter 2>/dev/null; then
        log "Reiniciado via systemctl issabel-callcenter"
        return
    fi
    if systemctl restart dialerd 2>/dev/null; then
        log "Reiniciado via systemctl dialerd"
        return
    fi
    if service dialerd restart 2>/dev/null; then
        log "Reiniciado via service dialerd"
        return
    fi
    if [[ -f "$DIALER_DIR/dialerd.pid" ]]; then
        local pid
        pid="$(cat "$DIALER_DIR/dialerd.pid" 2>/dev/null || true)"
        if [[ -n "${pid:-}" ]] && kill -0 "$pid" 2>/dev/null; then
            kill "$pid" || true
            sleep 1
        fi
    fi
    if [[ -x "$DIALER_DIR/dialerd" ]]; then
        (cd "$DIALER_DIR" && ./dialerd) || warn "Não foi possível iniciar dialerd automaticamente"
    else
        warn "Reinicie o discador manualmente"
    fi
}

print_summary() {
    cat <<EOF

============================================================
 Callsell dialer $VERSION — instalação concluída
============================================================
 Destino...: $DIALER_DIR
 Backup....: $BACKUP_ROOT

 Confirme:
  - dialerd.conf com host/usuário/senha corretos
  - campanhas com retry_after_seconds / pause_if_no_available_agent
  - logs em $DIALER_DIR/dialerd.log

============================================================
EOF
}

main() {
    echo "=== Callsell dialer installer v${VERSION} ==="
    require_root
    require_src
    install_files
    restart_dialer
    print_summary
}

main "$@"
