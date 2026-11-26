<?php
/* Busca de contatos da campanha por telefone (consola do agente). */

function agent_console_dsnCallCenter()
{
    global $arrConf;
    if (isset($arrConf['cadena_dsn']) && $arrConf['cadena_dsn'] !== '') {
        return $arrConf['cadena_dsn'];
    }
    $configPath = 'modules/agent_console/configs/default.conf.php';
    if (file_exists($configPath)) {
        $arrConfModule = array();
        require $configPath;
        if (isset($arrConfModule['cadena_dsn']) && $arrConfModule['cadena_dsn'] !== '') {
            return $arrConfModule['cadena_dsn'];
        }
    }
    return 'mysql://asterisk:asterisk@localhost/call_center';
}

function agent_console_obtenerDBCallCenter()
{
    require_once 'libs/paloSantoDB.class.php';
    return new paloDB(agent_console_dsnCallCenter());
}

class paloSantoCampaignContactSearch
{
    private $_db;
    public $errMsg = '';

    function __construct($oDB)
    {
        $this->_db = $oDB;
    }

    /**
     * @param int[]    $campaignIds
     * @param string   $phone
     * @param int      $limit
     * @return array
     */
    function buscarPorTelefone($campaignIds, $phone, $limit = 15)
    {
        $this->errMsg = '';
        $patterns = $this->_padroesTelefone($phone);
        if (count($patterns) === 0) {
            $this->errMsg = _tr('Enter at least 4 digits to search');
            return array();
        }

        $campaignIds = array_values(array_unique(array_filter(array_map('intval', (array)$campaignIds))));
        if (count($campaignIds) === 0) {
            $this->errMsg = _tr('No campaign available for contact lookup');
            return array();
        }

        $limit = max(1, min(30, (int)$limit));
        $placeholders = implode(',', array_fill(0, count($campaignIds), '?'));
        $phoneExpr = "REPLACE(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '-', ''), '(', ''), ')', '')";
        $phoneConds = array();
        $params = $campaignIds;
        foreach ($patterns as $p) {
            $phoneConds[] = "$phoneExpr LIKE ?";
            $params[] = '%'.$p.'%';
        }
        $params[] = $limit;

        $sql = 'SELECT c.id AS call_id, c.id_campaign, camp.name AS campaign_name, c.phone, c.status, '.
            'c.retries, c.dnc, c.start_time, c.end_time, c.duration, c.agent, c.failure_cause_txt '.
            'FROM calls c INNER JOIN campaign camp ON camp.id = c.id_campaign '.
            'WHERE c.id_campaign IN ('.$placeholders.') AND ('.implode(' OR ', $phoneConds).') '.
            'ORDER BY c.id DESC LIMIT ?';

        $rows = $this->_db->fetchTable($sql, TRUE, $params);
        if (!is_array($rows)) {
            $this->errMsg = _tr('Database error while searching contact').' - '.$this->_db->errMsg;
            return array();
        }
        if (count($rows) === 0) {
            return array();
        }

        $result = array();
        foreach ($rows as $row) {
            $callId = (int)$row['call_id'];
            $result[] = array(
                'call_id'       =>  $callId,
                'campaign_id'   =>  (int)$row['id_campaign'],
                'campaign_name' =>  $row['campaign_name'],
                'phone'         =>  $row['phone'],
                'status'        =>  $row['status'],
                'retries'       =>  (int)$row['retries'],
                'dnc'           =>  ((int)$row['dnc'] === 1),
                'start_time'    =>  $row['start_time'],
                'end_time'      =>  $row['end_time'],
                'duration'      =>  is_null($row['duration']) ? NULL : (int)$row['duration'],
                'agent'         =>  $row['agent'],
                'failure_cause' =>  $row['failure_cause_txt'],
                'attributes'    =>  $this->_leerAtributos($callId),
                'form_data'     =>  $this->_leerFormularios($callId),
            );
        }

        return $result;
    }

    private function _leerAtributos($callId)
    {
        $attrs = $this->_db->fetchTable(
            'SELECT columna, value, column_number FROM call_attribute '.
            'WHERE id_call = ? ORDER BY column_number ASC',
            TRUE,
            array($callId)
        );
        if (!is_array($attrs)) return array();

        $out = array();
        foreach ($attrs as $a) {
            $label = trim((string)$a['columna']);
            if ($label === '') $label = _tr('Field').' '.$a['column_number'];
            $out[] = array(
                'label' =>  $label,
                'value' =>  $a['value'],
            );
        }
        return $out;
    }

    private function _leerFormularios($callId)
    {
        $sql = <<<SQL
SELECT f.nombre AS form_name, ff.etiqueta AS field_label, fdr.value AS field_value
FROM form_data_recolected fdr
INNER JOIN form_field ff ON ff.id = fdr.id_form_field
INNER JOIN form f ON f.id = ff.id_form
WHERE fdr.id_calls = ?
ORDER BY f.nombre ASC, ff.orden ASC
SQL;
        $rows = $this->_db->fetchTable($sql, TRUE, array($callId));
        if (!is_array($rows)) return array();

        $out = array();
        foreach ($rows as $r) {
            $out[] = array(
                'form'  =>  $r['form_name'],
                'label' =>  $r['field_label'],
                'value' =>  $r['field_value'],
            );
        }
        return $out;
    }

    /**
     * Gera variantes do número para busca flexível (DDD, 0 tronco, etc.).
     *
     * @return string[]
     */
    private function _padroesTelefone($phone)
    {
        $digits = preg_replace('/\D+/', '', (string)$phone);
        if (strlen($digits) < 4) return array();

        $patterns = array($digits);
        if (strlen($digits) > 11 && $digits[0] === '0') {
            $patterns[] = substr($digits, 1);
        }
        if (strlen($digits) >= 10) {
            $patterns[] = substr($digits, -11);
            $patterns[] = substr($digits, -10);
            $patterns[] = substr($digits, -9);
            $patterns[] = substr($digits, -8);
        }

        $patterns = array_values(array_unique(array_filter($patterns, function ($p) {
            return strlen($p) >= 4;
        })));

        return $patterns;
    }
}

/**
 * Campanhas de saída cujas filas o agente atende.
 *
 * @return int[]
 */
function agent_console_resolverCampanhasBusca($oPaloConsola, $estado, $campaignIdPreferido = NULL)
{
    $ids = array();
    if (!is_null($campaignIdPreferido) && (int)$campaignIdPreferido > 0) {
        $ids[] = (int)$campaignIdPreferido;
    }

    if (!is_null($estado['callinfo']) && !empty($estado['callinfo']['campaign_id'])) {
        $ids[] = (int)$estado['callinfo']['campaign_id'];
    }

    $queues = agent_console_listarFilasAgente($oPaloConsola);
    $oDB = agent_console_obtenerDBCallCenter();
    if (is_object($oDB) && count($queues) > 0) {
        foreach ($queues as $q) {
            $row = $oDB->getFirstRowQuery(
                'SELECT id FROM campaign WHERE queue = ? LIMIT 1',
                TRUE,
                array($q)
            );
            if (is_array($row) && isset($row['id'])) {
                $ids[] = (int)$row['id'];
            }
        }
    }

    if (is_object($oDB)) {
        $activas = $oDB->fetchTable(
            "SELECT id FROM campaign WHERE estatus IN ('A', 'I') ORDER BY id DESC LIMIT 50",
            TRUE
        );
        if (is_array($activas)) {
            foreach ($activas as $r) $ids[] = (int)$r['id'];
        }
    }

    return array_values(array_unique(array_filter($ids)));
}

/**
 * @return string[]
 */
function agent_console_listarFilasAgente($oPaloConsola)
{
    $agentChannel = isset($_SESSION['callcenter']['agente']) ? $_SESSION['callcenter']['agente'] : NULL;
    if (is_null($agentChannel)) return array();

    $queues = array();
    $lista = $oPaloConsola->listarEstadoMonitoreoAgentes();
    if (!is_array($lista)) return array();

    foreach ($lista as $queueName => $agentes) {
        if (!is_array($agentes)) continue;
        foreach ($agentes as $channel => $info) {
            if ($channel !== $agentChannel || !is_array($info) ||
                !isset($info['agentstatus'])) {
                continue;
            }
            if (in_array($info['agentstatus'], array('online', 'oncall', 'paused'), TRUE)) {
                $queues[] = $queueName;
            }
        }
    }

    return array_values(array_unique($queues));
}
