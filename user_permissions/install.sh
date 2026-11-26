#!/bin/bash
#
# Callsell — permissões por usuário (panel_visibility + ACL patches)
#
set -euo pipefail

VERSION="$(cat "$(dirname "$(readlink -f "$0" 2>/dev/null || echo "$0")")/VERSION" 2>/dev/null || echo '1.0.0')"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WWW_ROOT="${WWW_ROOT:-/var/www/html}"
BACKUP_ROOT="/var/backups/callsell-user-permissions-$(date +%Y%m%d%H%M%S)"

log()  { echo -e "[\033[1;32mINFO\033[0m] $*"; }
warn() { echo -e "[\033[1;33mWARN\033[0m] $*"; }
err()  { echo -e "[\033[1;31mERR \033[0m] $*" >&2; }
die()  { err "$*"; exit 1; }

require_root() { [[ $EUID -eq 0 ]] || die "Execute como root."; }
require_issabel() {
    [[ -d "$WWW_ROOT/modules/userlist/plugins" ]] || die "Módulo userlist não encontrado"
    command -v mysql >/dev/null || die "mysql CLI não encontrado"
    [[ -f /etc/amportal.conf ]] || die "/etc/amportal.conf não encontrado"
}

amp_mysql() {
    local user pass host name
    user="$(grep -E '^AMPDBUSER=' /etc/amportal.conf 2>/dev/null | cut -d= -f2- | tr -d '\"' || true)"
    pass="$(grep -E '^AMPDBPASS=' /etc/amportal.conf 2>/dev/null | cut -d= -f2- | tr -d '\"' || true)"
    host="$(grep -E '^AMPDBHOST=' /etc/amportal.conf 2>/dev/null | cut -d= -f2- | tr -d '\"' || true)"
    name="$(grep -E '^AMPDBNAME=' /etc/amportal.conf 2>/dev/null | cut -d= -f2- | tr -d '\"' || true)"
    user="${user:-asteriskuser}"
    host="${host:-localhost}"
    name="${name:-asterisk}"
    if [[ -n "${pass:-}" ]]; then
        mysql -u"$user" -p"$pass" -h"$host" "$name" "$@"
    else
        mysql -u"$user" -h"$host" "$name" "$@"
    fi
}

backup_path() {
    local src="$1"
    local dst="$BACKUP_ROOT${src}"
    mkdir -p "$(dirname "$dst")"
    [[ -e "$src" ]] && /usr/bin/cp -a "$src" "$dst"
}

install_plugin() {
    log "Instalando plugin panel_visibility..."
    local dest="$WWW_ROOT/modules/userlist/plugins/panel_visibility"
    mkdir -p "$BACKUP_ROOT"
    if [[ -d "$dest" ]]; then
        backup_path "$dest"
        rm -rf "$dest"
    fi
    /usr/bin/cp -a "$SCRIPT_DIR/plugins/panel_visibility" "$dest"
    chown -R asterisk:asterisk "$dest"
    find "$dest" -type d -exec chmod 755 {} \;
    find "$dest" -type f -exec chmod 644 {} \;
}

install_patches() {
    log "Aplicando patches ACL em monitoring e cdrreport..."
    local f
    for f in index.php paloSantoMonitoring.class.php; do
        if [[ -f "$SCRIPT_DIR/patches/monitoring/$f" ]]; then
            if [[ "$f" == "paloSantoMonitoring.class.php" ]]; then
                backup_path "$WWW_ROOT/modules/monitoring/libs/$f"
                /usr/bin/cp -a "$SCRIPT_DIR/patches/monitoring/$f" "$WWW_ROOT/modules/monitoring/libs/$f"
                chown asterisk:asterisk "$WWW_ROOT/modules/monitoring/libs/$f"
            else
                backup_path "$WWW_ROOT/modules/monitoring/$f"
                /usr/bin/cp -a "$SCRIPT_DIR/patches/monitoring/$f" "$WWW_ROOT/modules/monitoring/$f"
                chown asterisk:asterisk "$WWW_ROOT/modules/monitoring/$f"
            fi
        fi
    done
    for f in en.lang pt-br.lang; do
        if [[ -f "$SCRIPT_DIR/patches/monitoring/$f" && -d "$WWW_ROOT/modules/monitoring/lang" ]]; then
            backup_path "$WWW_ROOT/modules/monitoring/lang/$f"
            /usr/bin/cp -a "$SCRIPT_DIR/patches/monitoring/$f" "$WWW_ROOT/modules/monitoring/lang/$f"
            chown asterisk:asterisk "$WWW_ROOT/modules/monitoring/lang/$f"
        fi
    done
    if [[ -f "$SCRIPT_DIR/patches/cdrreport/index.php" ]]; then
        backup_path "$WWW_ROOT/modules/cdrreport/index.php"
        /usr/bin/cp -a "$SCRIPT_DIR/patches/cdrreport/index.php" "$WWW_ROOT/modules/cdrreport/index.php"
        chown asterisk:asterisk "$WWW_ROOT/modules/cdrreport/index.php"
    fi
}

install_mysql_acl() {
    log "Criando/atualizando tabela pymecall_panel_acl..."
    amp_mysql < "$SCRIPT_DIR/setup/sql/pymecall_panel_acl.sql"
    local has_trunk
    has_trunk="$(amp_mysql -N -e "SHOW COLUMNS FROM pymecall_panel_acl LIKE 'trunk';" | wc -l || true)"
    if [[ "${has_trunk// /}" == "0" ]]; then
        log "Adicionando coluna trunk..."
        amp_mysql -e "ALTER TABLE pymecall_panel_acl ADD COLUMN trunk VARCHAR(80) DEFAULT NULL AFTER queue, ADD KEY idx_trunk (trunk);"
    fi
}

print_summary() {
    cat <<EOF

============================================================
 Callsell user_permissions $VERSION — instalação concluída
============================================================
 Plugin....: $WWW_ROOT/modules/userlist/plugins/panel_visibility
 MySQL.....: asterisk.pymecall_panel_acl
 Backup....: $BACKUP_ROOT

 Configure em System → Users → Visibilidade do painel.

============================================================
EOF
}

main() {
    echo "=== Callsell user_permissions installer v${VERSION} ==="
    require_root
    require_issabel
    install_plugin
    install_patches
    install_mysql_acl
    print_summary
}

main "$@"
