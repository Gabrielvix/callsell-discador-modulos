#!/bin/bash
#
# Instalador Callsell — Call Monitoring (control_panel) para Issabel 5
# Uso (como root):
#   git clone <URL_DO_REPO> callsell-modulos
#   cd callsell-modulos/call_monitoring && ./install.sh
#
set -euo pipefail

MODULE_NAME="call_monitoring"
VERSION="$(cat "$(dirname "$(readlink -f "$0" 2>/dev/null || echo "$0")")/VERSION" 2>/dev/null || echo '1.0.0')"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WWW_ROOT="${WWW_ROOT:-/var/www/html}"
DB_DIR="${DB_DIR:-/var/www/db}"
ASTERISK_CUSTOM="${ASTERISK_CUSTOM:-/etc/asterisk/extensions_custom.conf}"
BACKUP_ROOT="/var/backups/callsell-call-monitoring-$(date +%Y%m%d%H%M%S)"
MARKER_BEGIN="; BEGIN CNX CALL_MONITORING ASSISTENCIA DO NOT REMOVE THIS LINE"
MARKER_END="; END CNX CALL_MONITORING ASSISTENCIA DO NOT REMOVE THIS LINE"
INCLUDE_LINE="include => assistencia"

log()  { echo -e "[\033[1;32mINFO\033[0m] $*"; }
warn() { echo -e "[\033[1;33mWARN\033[0m] $*"; }
err()  { echo -e "[\033[1;31mERR \033[0m] $*" >&2; }
die()  { err "$*"; exit 1; }

require_root() {
    [[ $EUID -eq 0 ]] || die "Execute como root (sudo)."
}

require_issabel() {
    [[ -d "$WWW_ROOT/modules" ]] || die "Issabel não encontrado em $WWW_ROOT"
    [[ -d "$DB_DIR" ]] || die "Diretório de bancos Issabel não encontrado: $DB_DIR"
    command -v mysql >/dev/null || die "mysql CLI não encontrado"
    command -v sqlite3 >/dev/null || die "sqlite3 não encontrado"
}

amp_mysql() {
    # Carrega AMPDB* sem vazar para o ambiente global de forma interativa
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
    if [[ -e "$src" ]]; then
        cp -a "$src" "$dst"
    fi
}

install_module_files() {
    log "Instalando módulo control_panel..."
    mkdir -p "$BACKUP_ROOT"
    if [[ -d "$WWW_ROOT/modules/control_panel" ]]; then
        backup_path "$WWW_ROOT/modules/control_panel"
        rm -rf "$WWW_ROOT/modules/control_panel"
    fi
    cp -a "$SCRIPT_DIR/modules/control_panel" "$WWW_ROOT/modules/"
    chown -R asterisk:asterisk "$WWW_ROOT/modules/control_panel"
    find "$WWW_ROOT/modules/control_panel" -type d -exec chmod 755 {} \;
    find "$WWW_ROOT/modules/control_panel" -type f -exec chmod 644 {} \;
}

install_userlist_plugin() {
    log "Instalando plugin de visibilidade em Usuários (panel_visibility)..."
    local dest="$WWW_ROOT/modules/userlist/plugins/panel_visibility"
    [[ -d "$WWW_ROOT/modules/userlist/plugins" ]] || die "Módulo userlist não encontrado"
    if [[ -d "$dest" ]]; then
        backup_path "$dest"
        rm -rf "$dest"
    fi
    cp -a "$SCRIPT_DIR/plugins/panel_visibility" "$dest"
    chown -R asterisk:asterisk "$dest"
    find "$dest" -type d -exec chmod 755 {} \;
    find "$dest" -type f -exec chmod 644 {} \;
}

install_acl_patches() {
    log "Aplicando patches ACL em monitoring e cdrreport..."
    local f

    for f in index.php paloSantoMonitoring.class.php; do
        if [[ -f "$SCRIPT_DIR/patches/monitoring/$f" ]]; then
            if [[ "$f" == "paloSantoMonitoring.class.php" ]]; then
                backup_path "$WWW_ROOT/modules/monitoring/libs/$f"
                cp -a "$SCRIPT_DIR/patches/monitoring/$f" "$WWW_ROOT/modules/monitoring/libs/$f"
                chown asterisk:asterisk "$WWW_ROOT/modules/monitoring/libs/$f"
            else
                backup_path "$WWW_ROOT/modules/monitoring/$f"
                cp -a "$SCRIPT_DIR/patches/monitoring/$f" "$WWW_ROOT/modules/monitoring/$f"
                chown asterisk:asterisk "$WWW_ROOT/modules/monitoring/$f"
            fi
        fi
    done

    for f in en.lang pt-br.lang; do
        if [[ -f "$SCRIPT_DIR/patches/monitoring/$f" && -d "$WWW_ROOT/modules/monitoring/lang" ]]; then
            backup_path "$WWW_ROOT/modules/monitoring/lang/$f"
            cp -a "$SCRIPT_DIR/patches/monitoring/$f" "$WWW_ROOT/modules/monitoring/lang/$f"
            chown asterisk:asterisk "$WWW_ROOT/modules/monitoring/lang/$f"
        fi
    done

    if [[ -f "$SCRIPT_DIR/patches/cdrreport/index.php" ]]; then
        backup_path "$WWW_ROOT/modules/cdrreport/index.php"
        cp -a "$SCRIPT_DIR/patches/cdrreport/index.php" "$WWW_ROOT/modules/cdrreport/index.php"
        chown asterisk:asterisk "$WWW_ROOT/modules/cdrreport/index.php"
    fi
}

install_sqlite_design_db() {
    log "Garantindo SQLite control_panel_design.db..."
    local db="$DB_DIR/control_panel_design.db"
    if [[ ! -f "$db" ]]; then
        cp -a "$SCRIPT_DIR/setup/db/control_panel_design.db" "$db"
        chown asterisk:asterisk "$db"
        chmod 664 "$db"
        log "SQLite criado em $db"
    else
        backup_path "$db"
        # Garante coluna color (versão customizada do painel)
        local has_color
        has_color="$(sqlite3 "$db" "PRAGMA table_info(area);" | awk -F'|' '$2=="color"{print 1}')"
        if [[ -z "$has_color" ]]; then
            log "Adicionando coluna color em area..."
            sqlite3 "$db" "ALTER TABLE area ADD COLUMN color VARCHAR(7);"
            sqlite3 "$db" "UPDATE area SET color='#DEE4FA' WHERE color IS NULL OR color='';"
        fi
        chown asterisk:asterisk "$db"
        log "SQLite existente preservado (layout das áreas mantido)"
    fi
}

install_mysql_acl() {
    log "Criando/atualizando tabela pymecall_panel_acl no MySQL asterisk..."
    amp_mysql < "$SCRIPT_DIR/setup/sql/pymecall_panel_acl.sql"

    # Garante coluna trunk em upgrades antigos
    local has_trunk
    has_trunk="$(amp_mysql -N -e "SHOW COLUMNS FROM pymecall_panel_acl LIKE 'trunk';" | wc -l || true)"
    if [[ "${has_trunk// /}" == "0" ]]; then
        log "Adicionando coluna trunk..."
        amp_mysql -e "ALTER TABLE pymecall_panel_acl ADD COLUMN trunk VARCHAR(80) DEFAULT NULL AFTER queue, ADD KEY idx_trunk (trunk);"
    fi
}

ensure_from_internal_custom() {
    local conf="$1"
    if ! grep -q '^\[from-internal-custom\]' "$conf"; then
        log "Criando seção [from-internal-custom]..."
        {
            echo ""
            echo "[from-internal-custom]"
            echo "$INCLUDE_LINE"
            echo ""
        } >> "$conf"
        return
    fi

    # Garante include => assistencia dentro de [from-internal-custom]
    if awk '
        BEGIN{sec=0; found=0}
        /^\[from-internal-custom\]/{sec=1; next}
        /^\[/{if(sec==1){exit} ; sec=0}
        sec==1 && $0 ~ /^[[:space:]]*include[[:space:]]*=>[[:space:]]*assistencia[[:space:]]*$/ {found=1}
        END{exit found?0:1}
    ' "$conf"; then
        log "include => assistencia já presente em [from-internal-custom]"
    else
        log "Inserindo include => assistencia em [from-internal-custom]..."
        # Insere após o header da seção
        local tmp
        tmp="$(mktemp)"
        awk -v inc="$INCLUDE_LINE" '
            BEGIN{done=0}
            {
                print
                if (!done && $0 ~ /^\[from-internal-custom\]/) {
                    print inc
                    done=1
                }
            }
        ' "$conf" > "$tmp"
        cat "$tmp" > "$conf"
        rm -f "$tmp"
    fi
}

install_dialplan() {
    log "Instalando contexto dialplan [assistencia] em $ASTERISK_CUSTOM..."
    [[ -f "$ASTERISK_CUSTOM" ]] || touch "$ASTERISK_CUSTOM"
    backup_path "$ASTERISK_CUSTOM"

    ensure_from_internal_custom "$ASTERISK_CUSTOM"

    local fragment
    fragment="$(mktemp)"
    # Remove marcadores do fragmento fonte se existirem — vamos reaplicar com marcadores
    cat "$SCRIPT_DIR/setup/dialplan/assistencia.conf" > "$fragment"

    local tmp
    tmp="$(mktemp)"
    # Remove bloco antigo (se houver) e reescreve no final
    awk -v begin="$MARKER_BEGIN" -v end="$MARKER_END" '
        $0 == begin {skip=1; next}
        $0 == end {skip=0; next}
        !skip {print}
    ' "$ASTERISK_CUSTOM" > "$tmp"

    {
        cat "$tmp"
        echo ""
        cat "$fragment"
        echo ""
    } > "$ASTERISK_CUSTOM"

    rm -f "$tmp" "$fragment"
    chown asterisk:asterisk "$ASTERISK_CUSTOM"
    chmod 664 "$ASTERISK_CUSTOM"

    if command -v asterisk >/dev/null; then
        log "Recarregando dialplan Asterisk..."
        asterisk -rx "dialplan reload" >/dev/null || warn "Falha ao recarregar dialplan (verifique manualmente)"
    else
        warn "Comando asterisk não disponível — rode: asterisk -rx 'dialplan reload'"
    fi
}

install_menu_acl() {
    log "Registrando menu / ACL Call Monitoring..."
    if command -v issabel-menumerge >/dev/null; then
        issabel-menumerge "$SCRIPT_DIR/menu.xml" || warn "issabel-menumerge retornou erro (pode já estar registrado)"
    else
        warn "issabel-menumerge não encontrado — registrando via sqlite3"
        local menu_db="$DB_DIR/menu.db"
        local acl_db="$DB_DIR/acl.db"
        local exists
        exists="$(sqlite3 "$menu_db" "SELECT COUNT(*) FROM menu WHERE id='control_panel';")"
        if [[ "$exists" == "0" ]]; then
            sqlite3 "$menu_db" "INSERT INTO menu (id, IdParent, Link, Name, Type, order_no) VALUES ('control_panel','pbxconfig','','Call Monitoring','module',8);"
        else
            sqlite3 "$menu_db" "UPDATE menu SET Name='Call Monitoring', IdParent='pbxconfig', Type='module' WHERE id='control_panel';"
        fi

        local rid
        rid="$(sqlite3 "$acl_db" "SELECT id FROM acl_resource WHERE name='control_panel';")"
        if [[ -z "$rid" ]]; then
            sqlite3 "$acl_db" "INSERT INTO acl_resource (name, description) VALUES ('control_panel','Call Monitoring');"
            rid="$(sqlite3 "$acl_db" "SELECT id FROM acl_resource WHERE name='control_panel';")"
        fi

        # Permissão para administrator e supervisor (se existirem)
        local gid
        for gname in administrator supervisor; do
            gid="$(sqlite3 "$acl_db" "SELECT id FROM acl_group WHERE name='$gname';")"
            if [[ -n "$gid" && -n "$rid" ]]; then
                local gp
                gp="$(sqlite3 "$acl_db" "SELECT COUNT(*) FROM acl_group_permission WHERE id_group=$gid AND id_resource=$rid;")"
                if [[ "$gp" == "0" ]]; then
                    sqlite3 "$acl_db" "INSERT INTO acl_group_permission (id_group, id_resource) VALUES ($gid, $rid);"
                fi
            fi
        done
    fi

    # Atualiza descrição do menu se já existir
    if [[ -f "$DB_DIR/menu.db" ]]; then
        sqlite3 "$DB_DIR/menu.db" "UPDATE menu SET Name='Call Monitoring' WHERE id='control_panel';" 2>/dev/null || true
    fi
}

clear_templates_cache() {
    if [[ -d "$WWW_ROOT/var/templates_c" ]]; then
        find "$WWW_ROOT/var/templates_c" -type f -name '*panel*' -delete 2>/dev/null || true
        find "$WWW_ROOT/templates_c" -type f -name '*panel*' -delete 2>/dev/null || true
    fi
}

print_summary() {
    cat <<EOF

============================================================
 Callsell Call Monitoring $VERSION — instalação concluída
============================================================
 Módulo web.......: $WWW_ROOT/modules/control_panel
 Plugin usuários..: $WWW_ROOT/modules/userlist/plugins/panel_visibility
 MySQL ACL........: asterisk.pymecall_panel_acl
 SQLite design....: $DB_DIR/control_panel_design.db
 Dialplan.........: $ASTERISK_CUSTOM  ([assistencia] #777/#770)
 Backup...........: $BACKUP_ROOT

 Próximos passos:
  1) Abra PBX → Call Monitoring
  2) Em System → Users, configure "Visibilidade do painel"
     (ramais / filas / troncos por usuário)
  3) Teste escuta #777<ramal> e whisper #770<ramal>

============================================================
EOF
}

main() {
    echo "=== Callsell Call Monitoring installer v${VERSION} ==="
    require_root
    require_issabel

    # Se o script foi baixado sozinho via curl, o pacote precisa estar no disco
    [[ -d "$SCRIPT_DIR/modules/control_panel" ]] || die "Pacote incompleto. Clone o repositório e rode ./install.sh a partir de call_monitoring/"

    install_module_files
    install_userlist_plugin
    install_acl_patches
    install_sqlite_design_db
    install_mysql_acl
    install_dialplan
    install_menu_acl
    clear_templates_cache
    print_summary
}

main "$@"
