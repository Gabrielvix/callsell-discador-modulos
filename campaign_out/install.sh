#!/bin/bash
#
# Callsell — Campanha de saída (campaign_out)
#
# Uso (sempre pode instalar só este módulo):
#   ./install.sh                  # módulo + schema MySQL (seguro/idempotente)
#   ./install.sh --with-cron      # + cron do agent guard
#   ./install.sh --with-amd       # + dialplan [campaign-amd] genérico
#   ./install.sh --with-cron --with-amd
#   ./install.sh --all-extras     # cron + amd
#
# Não altera dialer, webphone nem call_monitoring.
#
set -euo pipefail

VERSION="$(cat "$(dirname "$(readlink -f "$0" 2>/dev/null || echo "$0")")/VERSION" 2>/dev/null || echo '1.0.0')"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WWW_ROOT="${WWW_ROOT:-/var/www/html}"
ASTERISK_CUSTOM="${ASTERISK_CUSTOM:-/etc/asterisk/extensions_custom.conf}"
BACKUP_ROOT="/var/backups/callsell-campaign-out-$(date +%Y%m%d%H%M%S)"
DEST="$WWW_ROOT/modules/campaign_out"
SRC="$SCRIPT_DIR/modules/campaign_out"
MARKER_BEGIN="; BEGIN CALLSELL CAMPAIGN_AMD DO NOT REMOVE THIS LINE"
MARKER_END="; END CALLSELL CAMPAIGN_AMD DO NOT REMOVE THIS LINE"

WITH_CRON=0
WITH_AMD=0
WITH_SCHEMA=1

log()  { echo -e "[\033[1;32mINFO\033[0m] $*"; }
warn() { echo -e "[\033[1;33mWARN\033[0m] $*"; }
err()  { echo -e "[\033[1;31mERR \033[0m] $*" >&2; }
die()  { err "$*"; exit 1; }

usage() {
    sed -n '2,14p' "$0" | sed 's/^# \?//'
    exit 0
}

parse_args() {
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --with-cron) WITH_CRON=1 ;;
            --with-amd) WITH_AMD=1 ;;
            --all-extras) WITH_CRON=1; WITH_AMD=1 ;;
            --skip-schema) WITH_SCHEMA=0 ;;
            -h|--help) usage ;;
            *) die "Opção desconhecida: $1 (use --help)" ;;
        esac
        shift
    done
}

require_root() { [[ $EUID -eq 0 ]] || die "Execute como root."; }
require_issabel() {
    [[ -d "$WWW_ROOT/modules" ]] || die "Issabel não encontrado em $WWW_ROOT"
    [[ -d "$SRC" ]] || die "Pacote incompleto: falta $SRC"
    command -v mysql >/dev/null || die "mysql CLI não encontrado"
    [[ -f /etc/amportal.conf ]] || die "/etc/amportal.conf não encontrado"
}

read_amp() {
    local key="$1" default="${2:-}"
    local val
    val="$(grep -E "^${key}=" /etc/amportal.conf 2>/dev/null | cut -d= -f2- | tr -d '\"' || true)"
    if [[ -n "${val:-}" ]]; then echo "$val"; else echo "$default"; fi
}

cc_mysql() {
    local user pass host conf dsn
    user="$(read_amp AMPDBUSER asterisk)"
    pass="$(read_amp AMPDBPASS asterisk)"
    host="$(read_amp AMPDBHOST localhost)"
    conf="$SRC/configs/default.conf.php"
    [[ -f "$DEST/configs/default.conf.php" ]] && conf="$DEST/configs/default.conf.php"
    if [[ -f "$conf" ]]; then
        dsn="$(grep -E "cadena_dsn" "$conf" 2>/dev/null | head -1 || true)"
        if [[ "$dsn" =~ mysql://([^:]+):([^@]+)@([^/]+)/ ]]; then
            user="${BASH_REMATCH[1]}"
            pass="${BASH_REMATCH[2]}"
            host="${BASH_REMATCH[3]}"
        fi
    fi
    if [[ -n "${pass:-}" ]]; then
        mysql -u"$user" -p"$pass" -h"$host" call_center "$@"
    else
        mysql -u"$user" -h"$host" call_center "$@"
    fi
}

backup_path() {
    local src="$1"
    local dst="$BACKUP_ROOT${src}"
    mkdir -p "$(dirname "$dst")"
    [[ -e "$src" ]] && /usr/bin/cp -a "$src" "$dst"
}

install_module() {
    log "Instalando módulo campaign_out (somente este módulo)..."
    mkdir -p "$BACKUP_ROOT"
    if [[ -d "$DEST" ]]; then
        backup_path "$DEST"
        # Preserva uploads locais se existirem
        if [[ -d "$DEST/tmp/uploads" ]] && [[ "$(find "$DEST/tmp/uploads" -type f 2>/dev/null | head -1)" ]]; then
            mkdir -p "$BACKUP_ROOT/uploads_preserve"
            /usr/bin/cp -a "$DEST/tmp/uploads/." "$BACKUP_ROOT/uploads_preserve/" 2>/dev/null || true
        fi
        rm -rf "$DEST"
    fi
    /usr/bin/cp -a "$SRC" "$DEST"
    mkdir -p "$DEST/tmp/uploads"
    if [[ -d "$BACKUP_ROOT/uploads_preserve" ]]; then
        /usr/bin/cp -a "$BACKUP_ROOT/uploads_preserve/." "$DEST/tmp/uploads/" 2>/dev/null || true
    fi
    chown -R asterisk:asterisk "$DEST"
    find "$DEST" -type d -exec chmod 755 {} \;
    find "$DEST" -type f -exec chmod 644 {} \;
    chmod 750 "$DEST/tmp" "$DEST/tmp/uploads"
    chown -R asterisk:asterisk "$DEST/tmp"
    [[ -f "$DEST/bin/campaign_agent_guard.php" ]] && chmod 755 "$DEST/bin/campaign_agent_guard.php"
    [[ -f "$DEST/bin/campaign_agent_guard_trigger.php" ]] && chmod 755 "$DEST/bin/campaign_agent_guard_trigger.php"
}

ensure_column() {
    local table="$1" column="$2" alter_sql="$3"
    local exists
    exists="$(cc_mysql -N -e "SHOW COLUMNS FROM \`${table}\` LIKE '${column}';" 2>/dev/null | wc -l || true)"
    if [[ "${exists// /}" == "0" ]]; then
        log "Adicionando ${table}.${column}..."
        cc_mysql -e "$alter_sql" || warn "Falha ao adicionar ${table}.${column} (verifique privilégio ALTER)"
    else
        log "Coluna ${table}.${column} já existe"
    fi
}

install_schema() {
    log "Aplicando schema call_center (idempotente)..."
    [[ -f "$SCRIPT_DIR/setup/sql/01_call_center_schema.sql" ]] || die "SQL ausente: setup/sql/01_call_center_schema.sql"
    cc_mysql < "$SCRIPT_DIR/setup/sql/01_call_center_schema.sql"

    ensure_column campaign retry_after_seconds \
        "ALTER TABLE \`campaign\` ADD COLUMN \`retry_after_seconds\` INT(10) UNSIGNED NOT NULL DEFAULT 60"
    ensure_column campaign pause_if_no_available_agent \
        "ALTER TABLE \`campaign\` ADD COLUMN \`pause_if_no_available_agent\` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1"
    ensure_column campaign auto_paused_no_agent \
        "ALTER TABLE \`campaign\` ADD COLUMN \`auto_paused_no_agent\` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0"
    ensure_column campaign predictive_amd \
        "ALTER TABLE \`campaign\` ADD COLUMN \`predictive_amd\` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0"
    ensure_column campaign enable_amd \
        "ALTER TABLE \`campaign\` ADD COLUMN \`enable_amd\` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0"
    ensure_column campaign outbound_context \
        "ALTER TABLE \`campaign\` ADD COLUMN \`outbound_context\` VARCHAR(80) NULL DEFAULT NULL"
    ensure_column campaign max_calls_per_trunk \
        "ALTER TABLE \`campaign\` ADD COLUMN \`max_calls_per_trunk\` INT(10) UNSIGNED NOT NULL DEFAULT 1"

    ensure_column calls disposition_code \
        "ALTER TABLE \`calls\` ADD COLUMN \`disposition_code\` VARCHAR(32) NULL DEFAULT NULL"
    ensure_column calls disposition_note \
        "ALTER TABLE \`calls\` ADD COLUMN \`disposition_note\` TEXT NULL"
    ensure_column calls disposition_at \
        "ALTER TABLE \`calls\` ADD COLUMN \`disposition_at\` DATETIME NULL DEFAULT NULL"
    ensure_column calls disposition_agent \
        "ALTER TABLE \`calls\` ADD COLUMN \`disposition_agent\` VARCHAR(64) NULL DEFAULT NULL"

    local has_entry
    has_entry="$(cc_mysql -N -e "SHOW TABLES LIKE 'call_entry';" 2>/dev/null | wc -l || true)"
    if [[ "${has_entry// /}" != "0" ]]; then
        ensure_column call_entry disposition_code \
            "ALTER TABLE \`call_entry\` ADD COLUMN \`disposition_code\` VARCHAR(32) NULL DEFAULT NULL"
        ensure_column call_entry disposition_note \
            "ALTER TABLE \`call_entry\` ADD COLUMN \`disposition_note\` TEXT NULL"
        ensure_column call_entry disposition_at \
            "ALTER TABLE \`call_entry\` ADD COLUMN \`disposition_at\` DATETIME NULL DEFAULT NULL"
        ensure_column call_entry disposition_agent \
            "ALTER TABLE \`call_entry\` ADD COLUMN \`disposition_agent\` VARCHAR(64) NULL DEFAULT NULL"
    fi

    cc_mysql -e \
        "INSERT IGNORE INTO campaign_trunk (id_campaign, trunk, orden)
         SELECT id, trunk, 0 FROM campaign WHERE trunk IS NOT NULL AND trunk != ''" \
        2>/dev/null || true

    log "Schema call_center OK"
}

ensure_cron() {
    log "Instalando cron do campaign_agent_guard (somente se ainda não existir)..."
    local tmp existing
    tmp="$(mktemp)"
    crontab -l 2>/dev/null > "$tmp" || true
    existing="$(grep -c 'campaign_agent_guard.php' "$tmp" || true)"

    if [[ "${existing// /}" == "0" ]]; then
        {
            echo "# Callsell campaign_agent_guard (a cada 15s via offsets)"
            echo '* * * * * /usr/bin/php /var/www/html/modules/campaign_out/bin/campaign_agent_guard.php >/dev/null 2>&1'
            echo '* * * * * sleep 15 && /usr/bin/php /var/www/html/modules/campaign_out/bin/campaign_agent_guard.php >/dev/null 2>&1'
            echo '* * * * * sleep 30 && /usr/bin/php /var/www/html/modules/campaign_out/bin/campaign_agent_guard.php >/dev/null 2>&1'
            echo '* * * * * sleep 45 && /usr/bin/php /var/www/html/modules/campaign_out/bin/campaign_agent_guard.php >/dev/null 2>&1'
        } >> "$tmp"
        crontab "$tmp"
        log "Cron instalado (4x/min)"
    else
        log "Cron já existe ($existing entrada(s)) — não alterado"
    fi
    rm -f "$tmp"
}

install_amd_dialplan() {
    local fragment="$SCRIPT_DIR/setup/dialplan/campaign_amd.conf"
    [[ -f "$fragment" ]] || die "Dialplan AMD ausente: $fragment"

    # Não mexe em contextos AMD customizados do cliente (ex.: campaign-amd-vendas)
    if grep -q '^\[campaign-amd\]' "$ASTERISK_CUSTOM" 2>/dev/null && ! grep -qF "$MARKER_BEGIN" "$ASTERISK_CUSTOM" 2>/dev/null; then
        warn "Já existe [campaign-amd] fora do bloco Callsell — não sobrescrevendo"
        warn "Revise $ASTERISK_CUSTOM manualmente ou use um Context próprio na campanha"
        return
    fi

    log "Injetando dialplan genérico [campaign-amd] (bloco marcado, idempotente)..."
    [[ -f "$ASTERISK_CUSTOM" ]] || touch "$ASTERISK_CUSTOM"
    backup_path "$ASTERISK_CUSTOM"

    local tmp
    tmp="$(mktemp)"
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
    rm -f "$tmp"

    chown asterisk:asterisk "$ASTERISK_CUSTOM" 2>/dev/null || true
    chmod 664 "$ASTERISK_CUSTOM" 2>/dev/null || true

    if command -v asterisk >/dev/null; then
        asterisk -rx "dialplan reload" >/dev/null || warn "Falha ao recarregar dialplan"
    else
        warn "Rode manualmente: asterisk -rx 'dialplan reload'"
    fi
    log "Dialplan [campaign-amd] OK — Context da campanha: campaign-amd (opcional)"
}

print_summary() {
    cat <<EOF

============================================================
 Callsell campaign_out $VERSION
============================================================
 Módulo........: $DEST
 Schema MySQL..: $([ "$WITH_SCHEMA" = 1 ] && echo aplicado || echo pulado)
 Cron guard....: $([ "$WITH_CRON" = 1 ] && echo solicitado || echo não (use --with-cron))
 Dialplan AMD..: $([ "$WITH_AMD" = 1 ] && echo solicitado || echo não (use --with-amd))
 Backup........: $BACKUP_ROOT

 Outros módulos (instalar à parte, se quiser):
  ../dialer/install.sh
  ../webphone_webrtc/install.sh
  ../call_monitoring/install.sh
  ../user_permissions/install.sh

============================================================
EOF
}

main() {
    parse_args "$@"
    echo "=== Callsell campaign_out installer v${VERSION} ==="
    require_root
    require_issabel
    install_module
    if [[ "$WITH_SCHEMA" = 1 ]]; then
        install_schema
    else
        warn "Schema pulado (--skip-schema). O PHP ainda tenta migrar ao abrir o módulo."
    fi
    if [[ "$WITH_CRON" = 1 ]]; then
        ensure_cron
    else
        warn "Cron não instalado. Para autodial com pausa sem agente: ./install.sh --with-cron"
    fi
    if [[ "$WITH_AMD" = 1 ]]; then
        install_amd_dialplan
    else
        log "AMD dialplan não instalado (opcional). Arquivo em setup/dialplan/campaign_amd.conf"
    fi
    print_summary
}

main "$@"
