<?php

class paloSantoCallDisposition
{
    private $_db;
    var $errMsg = '';

    function __construct($pDB)
    {
        $this->_db = $pDB;
    }

    function ensureSchema()
    {
        static $schemaReady = false;
        if ($schemaReady) {
            return true;
        }
        $schemaReady = (bool) campaign_out_ensure_disposition_schema($this->_db);
        return $schemaReady;
    }

    function listDispositions($activeOnly = true)
    {
        $sql = 'SELECT code, label_pt, retry_allowed, retry_delay_hours, add_to_dnc, requires_note FROM call_disposition';
        if ($activeOnly) {
            $sql .= ' WHERE active = 1';
        }
        $sql .= ' ORDER BY sort_order ASC, label_pt ASC';
        $rows = $this->_db->fetchTable($sql, true);
        return is_array($rows) ? $rows : array();
    }

    function getDisposition($code)
    {
        $rows = $this->_db->fetchTable(
            'SELECT * FROM call_disposition WHERE code = ? LIMIT 1',
            true,
            array($code)
        );
        return (is_array($rows) && count($rows) > 0) ? $rows[0] : null;
    }

    function saveCallDisposition($callId, $callType, $dispositionCode, $note, $agentNumber)
    {
        $callId = (int)$callId;
        if ($callId <= 0) {
            $this->errMsg = _tr('Invalid call ID');
            return false;
        }
        $disp = $this->getDisposition($dispositionCode);
        if (!is_array($disp)) {
            $this->errMsg = _tr('Invalid disposition code');
            return false;
        }
        if ((int)$disp['requires_note'] === 1 && trim((string)$note) === '') {
            $this->errMsg = _tr('Note is required for this disposition');
            return false;
        }

        $table = ($callType === 'incoming') ? 'call_entry' : 'calls';
        $idColumn = ($callType === 'incoming') ? 'id' : 'id';

        $r = $this->_db->genQuery(
            "UPDATE {$table} SET disposition_code = ?, disposition_note = ?, disposition_at = NOW(), disposition_agent = ? WHERE {$idColumn} = ?",
            array($dispositionCode, trim((string)$note), (string)$agentNumber, $callId)
        );
        if (!$r) {
            $this->errMsg = $this->_db->errMsg;
            return false;
        }

        if ($callType === 'outgoing' && (int)$disp['add_to_dnc'] === 1) {
            $phoneRow = $this->_db->getFirstRowQuery(
                'SELECT phone FROM calls WHERE id = ?',
                true,
                array($callId)
            );
            if (is_array($phoneRow) && isset($phoneRow['phone'])) {
                $this->_addToDnc($phoneRow['phone']);
                $this->_db->genQuery(
                    'UPDATE calls SET dnc = 1 WHERE id = ?',
                    array($callId)
                );
            }
        }

        return true;
    }

    private function _addToDnc($phone)
    {
        $exists = $this->_db->getFirstRowQuery(
            'SELECT COUNT(*) AS n FROM dont_call WHERE caller_id = ? AND status = ?',
            true,
            array($phone, 'A')
        );
        if (is_array($exists) && (int)$exists['n'] > 0) {
            return;
        }
        $this->_db->genQuery(
            'INSERT INTO dont_call (caller_id, date_income, status) VALUES (?, NOW(), ?)',
            array($phone, 'A')
        );
    }

    function recycleByDispositions($campaignId, array $codes)
    {
        $campaignId = (int)$campaignId;
        if ($campaignId <= 0 || count($codes) === 0) {
            $this->errMsg = _tr('Invalid recycle parameters');
            return false;
        }
        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $countRow = $this->_db->getFirstRowQuery(
            'SELECT COUNT(*) AS n FROM calls WHERE id_campaign = ? AND disposition_code IN ('.$placeholders.')',
            true,
            array_merge(array($campaignId), $codes)
        );
        $affected = is_array($countRow) ? (int)$countRow['n'] : 0;
        $params = array_merge($codes, array($campaignId));
        $sql = <<<SQL
UPDATE calls SET
    status = NULL, uniqueid = NULL, fecha_llamada = NULL, start_time = NULL, end_time = NULL,
    retries = 0, duration = NULL, id_agent = NULL, transfer = NULL,
    datetime_entry_queue = NULL, duration_wait = NULL, agent = NULL,
    failure_cause = NULL, failure_cause_txt = NULL, datetime_originate = NULL,
    trunk = NULL, scheduled = 0, disposition_code = NULL, disposition_note = NULL,
    disposition_at = NULL, disposition_agent = NULL
WHERE disposition_code IN ({$placeholders}) AND id_campaign = ?
SQL;
        $r = $this->_db->genQuery($sql, $params);
        if (!$r) {
            $this->errMsg = $this->_db->errMsg;
            return false;
        }
        return $affected;
    }

    function countByDisposition($campaignId)
    {
        $rows = $this->_db->fetchTable(
            'SELECT disposition_code, COUNT(*) AS total FROM calls WHERE id_campaign = ? AND disposition_code IS NOT NULL AND disposition_code != \'\' GROUP BY disposition_code',
            true,
            array((int)$campaignId)
        );
        if (!is_array($rows)) {
            return array();
        }
        $labels = array();
        foreach ($this->listDispositions(false) as $d) {
            $labels[$d['code']] = $d['label_pt'];
        }
        $out = array();
        foreach ($rows as $row) {
            $code = $row['disposition_code'];
            $out[] = array(
                'code'  => $code,
                'label' => isset($labels[$code]) ? $labels[$code] : $code,
                'total' => (int)$row['total'],
            );
        }
        return $out;
    }

    function listMailingColumnsForCampaign($campaignId)
    {
        $campaignId = (int) $campaignId;
        if ($campaignId <= 0) {
            return array();
        }

        $rows = $this->_db->fetchTable(
            'SELECT ca.columna, MIN(ca.column_number) AS column_number '.
            'FROM call_attribute ca '.
            'INNER JOIN calls c ON c.id = ca.id_call '.
            'WHERE c.id_campaign = ? '.
            'GROUP BY ca.columna '.
            'ORDER BY column_number ASC, ca.columna ASC',
            true,
            array($campaignId)
        );

        if (!is_array($rows)) {
            return array();
        }

        $columns = array();
        foreach ($rows as $row) {
            $label = trim((string) $row['columna']);
            if ($label !== '') {
                $columns[] = $label;
            }
        }

        return $columns;
    }

    private function _attachCnpjToRows(array $rows)
    {
        if (count($rows) === 0) {
            return $rows;
        }

        $callIds = array();
        foreach ($rows as $row) {
            if (isset($row['id'])) {
                $callIds[] = (int)$row['id'];
            }
        }
        if (count($callIds) === 0) {
            return $rows;
        }

        $placeholders = implode(',', array_fill(0, count($callIds), '?'));
        $attrs = $this->_db->fetchTable(
            'SELECT id_call, columna, value, column_number FROM call_attribute '.
            'WHERE id_call IN ('.$placeholders.') '.
            'ORDER BY id_call ASC, column_number ASC',
            true,
            $callIds
        );
        $cnpjByCall = array();
        $mailingByCall = array();
        if (is_array($attrs)) {
            foreach ($attrs as $attr) {
                $callId = (int) $attr['id_call'];
                $label = trim((string) $attr['columna']);
                if ($label === '') {
                    continue;
                }

                if (!isset($mailingByCall[$callId])) {
                    $mailingByCall[$callId] = array();
                }
                $mailingByCall[$callId][$label] = $attr['value'];

                if (!isset($cnpjByCall[$callId])) {
                    $labelUpper = strtoupper($label);
                    if ($labelUpper === 'CNPJ' || strpos($labelUpper, 'CNPJ') !== false) {
                        $cnpjByCall[$callId] = $attr['value'];
                    }
                }
            }
        }

        foreach ($rows as $idx => $row) {
            $callId = isset($row['id']) ? (int)$row['id'] : 0;
            $rows[$idx]['cnpj'] = isset($cnpjByCall[$callId]) ? $cnpjByCall[$callId] : '';
            $rows[$idx]['mailing_attributes'] = isset($mailingByCall[$callId])
                ? $mailingByCall[$callId]
                : array();
        }

        return $rows;
    }

    private function _callListDateExpression()
    {
        return 'COALESCE(c.disposition_at, c.start_time, c.fecha_llamada, c.datetime_originate)';
    }

    private function _dncListDateExpression()
    {
        return 'COALESCE(dc.date_income, c.disposition_at, c.start_time, c.fecha_llamada, c.datetime_originate)';
    }

    private function _appendDateRangeFilter($dateExpression, $dateFrom, $dateTo, array &$params)
    {
        $sql = '';

        if ($dateFrom !== null && $dateFrom !== '') {
            $sql .= ' AND '.$dateExpression.' >= ? ';
            $params[] = $dateFrom.' 00:00:00';
        }

        if ($dateTo !== null && $dateTo !== '') {
            $sql .= ' AND '.$dateExpression.' <= ? ';
            $params[] = $dateTo.' 23:59:59';
        }

        return $sql;
    }

    private function _searchCallsResult(array $rows, $total)
    {
        if (!is_array($rows)) {
            $this->errMsg = $this->_db->errMsg;

            return false;
        }

        return array(
            'rows'  => $this->_attachCnpjToRows($rows),
            'total' => (int) $total,
        );
    }

    function searchCallsByDisposition($campaignId, $dispositionCode, $dateFrom = null, $dateTo = null, $offset = null, $limit = null)
    {
        $campaignId = (int) $campaignId;
        $dispositionCode = trim((string) $dispositionCode);
        if ($campaignId <= 0 || $dispositionCode === '') {
            $this->errMsg = _tr('Invalid list parameters');

            return false;
        }

        $dateExpression = $this->_callListDateExpression();
        $params = array($campaignId, $dispositionCode);
        $dateSql = $this->_appendDateRangeFilter($dateExpression, $dateFrom, $dateTo, $params);

        $countRow = $this->_db->getFirstRowQuery(
            'SELECT COUNT(*) AS total FROM calls c WHERE c.id_campaign = ? AND c.disposition_code = ?'.$dateSql,
            true,
            $params
        );
        if (!is_array($countRow)) {
            $this->errMsg = $this->_db->errMsg;

            return false;
        }

        $sql = <<<SQL
SELECT
    c.id,
    c.phone,
    c.status,
    c.disposition_code,
    c.disposition_note,
    c.disposition_at,
    c.disposition_agent,
    c.start_time,
    c.fecha_llamada,
    c.datetime_originate,
    c.duration,
    c.retries,
    {$dateExpression} AS call_datetime,
    a.number AS agent_number
FROM calls c
LEFT JOIN agent a ON c.id_agent = a.id
WHERE c.id_campaign = ? AND c.disposition_code = ?
{$dateSql}
ORDER BY {$dateExpression} DESC, c.id DESC
SQL;

        $listParams = $params;
        if ($limit !== null) {
            $sql .= ' LIMIT ? OFFSET ?';
            $listParams[] = (int) $limit;
            $listParams[] = max(0, (int) $offset);
        }

        $rows = $this->_db->fetchTable($sql, true, $listParams);

        return $this->_searchCallsResult($rows, $countRow['total']);
    }

    function searchCallsByStatus($campaignId, $status, $dateFrom = null, $dateTo = null, $offset = null, $limit = null)
    {
        $campaignId = (int) $campaignId;
        $status = trim((string) $status);
        if ($campaignId <= 0 || $status === '') {
            $this->errMsg = _tr('Invalid list parameters');

            return false;
        }

        $dateExpression = $this->_callListDateExpression();
        $params = array($campaignId, $status);
        $dateSql = $this->_appendDateRangeFilter($dateExpression, $dateFrom, $dateTo, $params);

        $countRow = $this->_db->getFirstRowQuery(
            'SELECT COUNT(*) AS total FROM calls c WHERE c.id_campaign = ? AND c.status LIKE ?'.$dateSql,
            true,
            $params
        );
        if (!is_array($countRow)) {
            $this->errMsg = $this->_db->errMsg;

            return false;
        }

        $sql = <<<SQL
SELECT
    c.id,
    c.phone,
    c.status,
    c.disposition_code,
    c.disposition_note,
    c.disposition_at,
    c.disposition_agent,
    c.start_time,
    c.fecha_llamada,
    c.datetime_originate,
    c.duration,
    c.retries,
    {$dateExpression} AS call_datetime,
    a.number AS agent_number
FROM calls c
LEFT JOIN agent a ON c.id_agent = a.id
WHERE c.id_campaign = ? AND c.status LIKE ?
{$dateSql}
ORDER BY {$dateExpression} DESC, c.id DESC
SQL;

        $listParams = $params;
        if ($limit !== null) {
            $sql .= ' LIMIT ? OFFSET ?';
            $listParams[] = (int) $limit;
            $listParams[] = max(0, (int) $offset);
        }

        $rows = $this->_db->fetchTable($sql, true, $listParams);

        return $this->_searchCallsResult($rows, $countRow['total']);
    }

    function listCallsByDisposition($campaignId, $dispositionCode)
    {
        $result = $this->searchCallsByDisposition($campaignId, $dispositionCode);

        return is_array($result) ? $result['rows'] : false;
    }

    function listCallsByStatus($campaignId, $status)
    {
        $result = $this->searchCallsByStatus($campaignId, $status);

        return is_array($result) ? $result['rows'] : false;
    }

    function countDncContacts($campaignId)
    {
        $campaignId = (int)$campaignId;
        if ($campaignId <= 0) {
            return 0;
        }

        $row = $this->_db->getFirstRowQuery(
            'SELECT COUNT(*) AS total FROM calls WHERE id_campaign = ? AND dnc = 1',
            true,
            array($campaignId)
        );

        return is_array($row) ? (int)$row['total'] : 0;
    }

    function searchDncContacts($campaignId, $dateFrom = null, $dateTo = null, $offset = null, $limit = null)
    {
        $campaignId = (int) $campaignId;
        if ($campaignId <= 0) {
            $this->errMsg = _tr('Invalid list parameters');

            return false;
        }

        $dateExpression = $this->_dncListDateExpression();
        $params = array($campaignId);
        $dateSql = $this->_appendDateRangeFilter($dateExpression, $dateFrom, $dateTo, $params);

        $countRow = $this->_db->getFirstRowQuery(
            <<<SQL
SELECT COUNT(*) AS total
FROM calls c
LEFT JOIN dont_call dc ON dc.caller_id = c.phone AND dc.status = 'A'
WHERE c.id_campaign = ? AND c.dnc = 1
{$dateSql}
SQL
            ,
            true,
            $params
        );
        if (!is_array($countRow)) {
            $this->errMsg = $this->_db->errMsg;

            return false;
        }

        $sql = <<<SQL
SELECT
    c.id,
    c.phone,
    c.status,
    c.disposition_code,
    c.disposition_note,
    c.disposition_at,
    c.disposition_agent,
    c.start_time,
    c.fecha_llamada,
    c.datetime_originate,
    c.duration,
    c.retries,
    dc.date_income AS dnc_date,
    {$dateExpression} AS call_datetime
FROM calls c
LEFT JOIN dont_call dc ON dc.caller_id = c.phone AND dc.status = 'A'
WHERE c.id_campaign = ? AND c.dnc = 1
{$dateSql}
ORDER BY {$dateExpression} DESC, c.id DESC
SQL;

        $listParams = $params;
        if ($limit !== null) {
            $sql .= ' LIMIT ? OFFSET ?';
            $listParams[] = (int) $limit;
            $listParams[] = max(0, (int) $offset);
        }

        $rows = $this->_db->fetchTable($sql, true, $listParams);

        return $this->_searchCallsResult($rows, $countRow['total']);
    }

    function listDncContacts($campaignId)
    {
        $result = $this->searchDncContacts($campaignId);

        return is_array($result) ? $result['rows'] : false;
    }
}

function campaign_out_disposition_defaults()
{
    return array(
        array('INTERESTED', 'Cliente quer o produto', 0, 0, 0, 0, 10),
        array('QUALIFIED', 'Tem perfil para o produto', 0, 0, 0, 0, 20),
        array('CLIENTE_VIVO', 'Cliente Vivo', 0, 0, 0, 0, 25),
        array('PROPOSAL_SENT', 'Proposta enviada', 0, 0, 0, 0, 28),
        array('SCHEDULED', 'Agendou horário', 1, 24, 0, 1, 30),
        array('CALLBACK', 'Ligar mais tarde', 1, 4, 0, 0, 40),
        array('VOICEMAIL', 'Caixa postal', 1, 24, 0, 0, 50),
        array('NO_INTEREST', 'Sem interesse', 0, 0, 0, 0, 60),
        array('NO_VIABILITY', 'Sem Viabilidade', 0, 0, 0, 0, 65),
        array('DNC', 'Pediu para não ligar mais', 0, 0, 1, 0, 70),
        array('WRONG_NUMBER', 'Número errado', 0, 0, 0, 0, 80),
        array('INVALID_PHONE', 'Telefone inválido', 0, 0, 0, 0, 85),
        array('BUSY', 'Ocupado / retornar depois', 1, 2, 0, 0, 90),
        array('AMD_MACHINE', 'Caixa postal (detecção automática)', 1, 24, 0, 0, 55),
    );
}

function campaign_out_ensure_disposition_schema($pDB)
{
    if (is_object($pDB) && get_class($pDB) === 'paloDB') {
        if ($pDB->connStatus || !($pDB->conn instanceof PDO)) {
            return false;
        }
        return campaign_out_ensure_disposition_schema_pdo($pDB->conn);
    }
    if ($pDB instanceof PDO) {
        return campaign_out_ensure_disposition_schema_pdo($pDB);
    }
    if ($pDB instanceof mysqli) {
        return campaign_out_ensure_disposition_schema_mysqli($pDB);
    }
    return false;
}

function campaign_out_ensure_disposition_schema_pdo(PDO $conn)
{
    $ensure = function ($table, $column, $alterSql) use ($conn) {
        $stmt = $conn->prepare('SHOW COLUMNS FROM `'.$table.'` LIKE ?');
        $stmt->execute(array($column));
        if ($stmt->fetch()) {
            return true;
        }
        return (bool)$conn->exec($alterSql);
    };

    foreach (array(
        array('calls', 'disposition_code', "ALTER TABLE `calls` ADD COLUMN `disposition_code` VARCHAR(32) NULL DEFAULT NULL"),
        array('calls', 'disposition_note', "ALTER TABLE `calls` ADD COLUMN `disposition_note` TEXT NULL"),
        array('calls', 'disposition_at', "ALTER TABLE `calls` ADD COLUMN `disposition_at` DATETIME NULL DEFAULT NULL"),
        array('calls', 'disposition_agent', "ALTER TABLE `calls` ADD COLUMN `disposition_agent` VARCHAR(64) NULL DEFAULT NULL"),
        array('call_entry', 'disposition_code', "ALTER TABLE `call_entry` ADD COLUMN `disposition_code` VARCHAR(32) NULL DEFAULT NULL"),
        array('call_entry', 'disposition_note', "ALTER TABLE `call_entry` ADD COLUMN `disposition_note` TEXT NULL"),
        array('call_entry', 'disposition_at', "ALTER TABLE `call_entry` ADD COLUMN `disposition_at` DATETIME NULL DEFAULT NULL"),
        array('call_entry', 'disposition_agent', "ALTER TABLE `call_entry` ADD COLUMN `disposition_agent` VARCHAR(64) NULL DEFAULT NULL"),
        array('campaign', 'enable_amd', "ALTER TABLE `campaign` ADD COLUMN `enable_amd` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0"),
    ) as $spec) {
        // call_entry pode não existir em instalações mínimas
        if ($spec[0] === 'call_entry') {
            $chk = $conn->query("SHOW TABLES LIKE 'call_entry'");
            if (!$chk || !$chk->fetch()) {
                continue;
            }
        }
        $ensure($spec[0], $spec[1], $spec[2]);
    }

    $conn->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `call_disposition` (
    `code` VARCHAR(32) NOT NULL,
    `label_pt` VARCHAR(128) NOT NULL,
    `retry_allowed` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `retry_delay_hours` INT UNSIGNED NOT NULL DEFAULT 24,
    `add_to_dnc` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `requires_note` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    `active` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8
SQL
    );

    $ins = $conn->prepare(
        'INSERT IGNORE INTO call_disposition (code, label_pt, retry_allowed, retry_delay_hours, add_to_dnc, requires_note, sort_order) VALUES (?,?,?,?,?,?,?)'
    );
    foreach (campaign_out_disposition_defaults() as $d) {
        $ins->execute($d);
    }

    campaign_out_sync_disposition_defaults_pdo($conn);

    return true;
}

function campaign_out_sync_disposition_defaults_pdo(PDO $conn)
{
    $upd = $conn->prepare(
        'UPDATE call_disposition SET label_pt = ?, retry_allowed = ?, retry_delay_hours = ?, add_to_dnc = ?, requires_note = ?, sort_order = ? WHERE code = ?'
    );
    foreach (campaign_out_disposition_defaults() as $d) {
        $upd->execute(array($d[1], $d[2], $d[3], $d[4], $d[5], $d[6], $d[0]));
    }
}

function campaign_out_ensure_disposition_schema_mysqli(mysqli $conn)
{
    $ensure = function ($table, $column, $alterSql) use ($conn) {
        $table = $conn->real_escape_string($table);
        $column = $conn->real_escape_string($column);
        $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
        if ($res && $res->num_rows > 0) {
            return true;
        }
        return (bool)$conn->query($alterSql);
    };

    foreach (array(
        array('calls', 'disposition_code', "ALTER TABLE `calls` ADD COLUMN `disposition_code` VARCHAR(32) NULL DEFAULT NULL"),
        array('calls', 'disposition_note', "ALTER TABLE `calls` ADD COLUMN `disposition_note` TEXT NULL"),
        array('calls', 'disposition_at', "ALTER TABLE `calls` ADD COLUMN `disposition_at` DATETIME NULL DEFAULT NULL"),
        array('calls', 'disposition_agent', "ALTER TABLE `calls` ADD COLUMN `disposition_agent` VARCHAR(64) NULL DEFAULT NULL"),
        array('call_entry', 'disposition_code', "ALTER TABLE `call_entry` ADD COLUMN `disposition_code` VARCHAR(32) NULL DEFAULT NULL"),
        array('call_entry', 'disposition_note', "ALTER TABLE `call_entry` ADD COLUMN `disposition_note` TEXT NULL"),
        array('call_entry', 'disposition_at', "ALTER TABLE `call_entry` ADD COLUMN `disposition_at` DATETIME NULL DEFAULT NULL"),
        array('call_entry', 'disposition_agent', "ALTER TABLE `call_entry` ADD COLUMN `disposition_agent` VARCHAR(64) NULL DEFAULT NULL"),
        array('campaign', 'enable_amd', "ALTER TABLE `campaign` ADD COLUMN `enable_amd` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0"),
    ) as $spec) {
        if ($spec[0] === 'call_entry') {
            $chk = $conn->query("SHOW TABLES LIKE 'call_entry'");
            if (!$chk || $chk->num_rows === 0) {
                continue;
            }
        }
        $ensure($spec[0], $spec[1], $spec[2]);
    }

    $conn->query(<<<SQL
CREATE TABLE IF NOT EXISTS `call_disposition` (
    `code` VARCHAR(32) NOT NULL,
    `label_pt` VARCHAR(128) NOT NULL,
    `retry_allowed` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `retry_delay_hours` INT UNSIGNED NOT NULL DEFAULT 24,
    `add_to_dnc` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `requires_note` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    `active` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8
SQL
    );

    $stmt = $conn->prepare(
        'INSERT IGNORE INTO call_disposition (code, label_pt, retry_allowed, retry_delay_hours, add_to_dnc, requires_note, sort_order) VALUES (?,?,?,?,?,?,?)'
    );
    foreach (campaign_out_disposition_defaults() as $d) {
        $stmt->bind_param('ssiiiii', $d[0], $d[1], $d[2], $d[3], $d[4], $d[5], $d[6]);
        $stmt->execute();
    }

    campaign_out_sync_disposition_defaults_mysqli($conn);

    return true;
}

function campaign_out_sync_disposition_defaults_mysqli(mysqli $conn)
{
    $upd = $conn->prepare(
        'UPDATE call_disposition SET label_pt = ?, retry_allowed = ?, retry_delay_hours = ?, add_to_dnc = ?, requires_note = ?, sort_order = ? WHERE code = ?'
    );
    foreach (campaign_out_disposition_defaults() as $d) {
        $upd->bind_param('siiiiis', $d[1], $d[2], $d[3], $d[4], $d[5], $d[6], $d[0]);
        $upd->execute();
    }
}
