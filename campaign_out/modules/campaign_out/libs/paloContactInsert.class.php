<?php
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
 Codificación: UTF-8
 +----------------------------------------------------------------------+
 | Issabel version 0.5                                                  |
 | http://www.issabel.org                                               |
 +----------------------------------------------------------------------+
 | Copyright (c) 2006 Palosanto Solutions S. A.                         |
 +----------------------------------------------------------------------+
 | The contents of this file are subject to the General Public License  |
 | (GPL) Version 2 (the "License"); you may not use this file except in |
 | compliance with the License. You may obtain a copy of the License at |
 | http://www.opensource.org/licenses/gpl-license.php                   |
 |                                                                      |
 | Software distributed under the License is distributed on an "AS IS"  |
 | basis, WITHOUT WARRANTY OF ANY KIND, either express or implied. See  |
 | the License for the specific language governing rights and           |
 | limitations under the License.                                       |
 +----------------------------------------------------------------------+
 | The Initial Developer of the Original Code is PaloSanto Solutions    |
 +----------------------------------------------------------------------+
 $Id: paloSantoCampaignCC.class.php,v 1.2 2008/06/06 07:15:07 cbarcos Exp $ */

class paloContactInsert
{
    const PHONE_MAX_LEN = 32;
    const COLUMNA_MAX_LEN = 30;
    const VALUE_MAX_LEN = 128;

    private $_id_campaign;
    private $_db;
    private $_sth_dnc;
    private $_sth_contact_number;
    private $_sth_attribute;
    private $_sth_existing_contact;
    var $errMsg = NULL;
    private $_stats = array(
        'inserted' => 0,
        'skipped_duplicate' => 0,
    );

    /** @var array|null mapa caller_id => true (DNC ativo) */
    private $_dncCache = null;

    /** Quando a campanha acabou de ser limpa, evita SELECT por telefone em cada linha. */
    private $_skipDuplicateCheck = false;

    /** Buffer de contatos para INSERT multi-row */
    private $_pending = array();

    private $_batchSize = 250;

    function __construct($db, $idCampaign)
    {
        if (get_class($db) == 'paloDB') $db = $db->conn;
        if (get_class($db) != 'PDO') die ('Expected PDO, got '.get_class($db));
        $this->_db = $db;
        $this->_id_campaign = $idCampaign;

        $this->_sth_dnc = $this->_db->prepare(
            'SELECT COUNT(*) AS N FROM dont_call WHERE caller_id = ? AND status = ?');
        $this->_sth_contact_number = $this->_db->prepare(
            'INSERT INTO calls (id_campaign, phone, status, dnc) VALUES (?, ?, NULL, ?)');
        $this->_sth_attribute = $this->_db->prepare(
            'INSERT INTO call_attribute (id_call, columna, value, column_number) VALUES (?, ?, ?, ?)');
        $this->_sth_existing_contact = $this->_db->prepare(
            'SELECT id FROM calls WHERE id_campaign = ? AND phone = ? LIMIT 1');
    }

    function setSkipDuplicateCheck($skip)
    {
        $this->_skipDuplicateCheck = (bool)$skip;
    }

    function setBatchSize($size)
    {
        $size = (int)$size;
        if ($size >= 25 && $size <= 1000) {
            $this->_batchSize = $size;
        }
    }

    function beforeBatchInsert()
    {
        $this->_dncCache = array();
        try {
            $sth = $this->_db->query("SELECT caller_id FROM dont_call WHERE status = 'A'");
            if ($sth) {
                while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
                    if (isset($row['caller_id']) && $row['caller_id'] !== '') {
                        $this->_dncCache[(string)$row['caller_id']] = true;
                    }
                }
                $sth->closeCursor();
            }
        } catch (Exception $e) {
            $this->_dncCache = null;
        }
        $this->_pending = array();
        return TRUE;
    }

    /**
     * Procedimiento para insertar un contacto a la campaña. El formato de los
     * atributos en el parámetro $attributes es un arreglo cuya clave es el
     * número de columna correspondiente al atributo y cuyo valor es una tupla
     * cuyo primer elemento es la etiqueta del atributo y cuyo segundo elemento
     * es el valor cadena del atributo.
     *
     * @param string    $number     Número del contacto a llamar
     * @param array     $attributes Atributos del contacto.
     *
     * @return  ID del contacto en la tabla calls, ou NULL en error, ou TRUE se buffered.
     */
    function insertOneContact($number, $attributes)
    {
        $this->errMsg = NULL;
        $number = self::_truncate((string)$number, self::PHONE_MAX_LEN);
        if ($number === '') {
            $this->errMsg = _tr('On number insert').': empty phone';
            return NULL;
        }

        if (!$this->_skipDuplicateCheck) {
            $r = $this->_sth_existing_contact->execute(array($this->_id_campaign, $number));
            if (!$r) {
                $this->errMsg = _tr('On duplicate contact lookup').': '.print_r($this->_sth_existing_contact->errorInfo(), TRUE);
                return NULL;
            }
            $existingContact = $this->_sth_existing_contact->fetch(PDO::FETCH_ASSOC);
            $this->_sth_existing_contact->closeCursor();
            if (is_array($existingContact) && isset($existingContact['id'])) {
                $this->_stats['skipped_duplicate']++;
                return (int)$existingContact['id'];
            }
        }

        $iDNC = $this->_isDnc($number) ? 1 : 0;

        $normalizedAttrs = array();
        foreach ($attributes as $iNumColumna => $attr) {
            $label = isset($attr[0]) ? (string)$attr[0] : '';
            $value = isset($attr[1]) ? (string)$attr[1] : '';
            if ($value === '' && (is_null($attr[1]) || $attr[1] === '')) {
                $value = '';
            }
            $normalizedAttrs[(int)$iNumColumna] = array(
                self::_truncate($label, self::COLUMNA_MAX_LEN),
                self::_truncate($value, self::VALUE_MAX_LEN),
            );
        }

        $this->_pending[] = array(
            'phone'      => $number,
            'dnc'        => $iDNC,
            'attributes' => $normalizedAttrs,
        );

        if (count($this->_pending) >= $this->_batchSize) {
            if (!$this->_flushBatch()) {
                return NULL;
            }
        }

        return TRUE;
    }

    function afterBatchInsert()
    {
        if (!$this->_flushBatch()) {
            return FALSE;
        }

        $sth = $this->_db->prepare(
            'UPDATE campaign SET estatus = ? WHERE id = ? AND estatus IN (?, ?)'
        );
        $r = $sth->execute(array('A', $this->_id_campaign, 'T', 'I'));
        if (!$r) {
            $this->errMsg = _tr('On campaign reactivation').': '.print_r($sth->errorInfo(), TRUE);
            return FALSE;
        }
        return TRUE;
    }

    function getStats()
    {
        return $this->_stats;
    }

    private static function _truncate($value, $maxLen)
    {
        $value = (string)$value;
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $maxLen, 'UTF-8');
        }
        return substr($value, 0, $maxLen);
    }

    private function _isDnc($number)
    {
        if (is_array($this->_dncCache)) {
            return isset($this->_dncCache[(string)$number]);
        }

        $r = $this->_sth_dnc->execute(array($number, 'A'));
        if (!$r) {
            $this->errMsg = 'On DNC lookup: '.print_r($this->_sth_dnc->errorInfo(), TRUE);
            return false;
        }
        $tupla = $this->_sth_dnc->fetch(PDO::FETCH_ASSOC);
        $this->_sth_dnc->closeCursor();
        return (isset($tupla['N']) && $tupla['N'] != 0);
    }

    /**
     * Resolve IDs reais gerados pelo INSERT multi-row (não assume consecutividade).
     */
    private function _resolveInsertedIds(array $phones, $firstId)
    {
        $ids = array();
        if ($firstId > 0 && count($phones) > 0) {
            // Caminho rápido quando auto_increment é contínuo
            $placeholders = implode(',', array_fill(0, count($phones), '?'));
            $params = $phones;
            array_unshift($params, $this->_id_campaign);
            $sth = $this->_db->prepare(
                "SELECT id, phone FROM calls WHERE id_campaign = ? AND phone IN ($placeholders) ORDER BY id ASC"
            );
            if ($sth->execute($params)) {
                while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
                    $ids[] = (int)$row['id'];
                }
                $sth->closeCursor();
            }
        }
        if (count($ids) === count($phones)) {
            return $ids;
        }

        // Fallback: assume consecutividade a partir de lastInsertId
        $fallback = array();
        for ($i = 0; $i < count($phones); $i++) {
            $fallback[] = $firstId + $i;
        }
        return $fallback;
    }

    private function _flushBatch()
    {
        if (count($this->_pending) === 0) {
            return TRUE;
        }

        $batch = $this->_pending;
        $this->_pending = array();
        $n = count($batch);

        $callPlaceholders = array();
        $callParams = array();
        $phones = array();
        foreach ($batch as $item) {
            $callPlaceholders[] = '(?, ?, NULL, ?)';
            $callParams[] = $this->_id_campaign;
            $callParams[] = $item['phone'];
            $callParams[] = $item['dnc'];
            $phones[] = $item['phone'];
        }

        $sqlCalls = 'INSERT INTO calls (id_campaign, phone, status, dnc) VALUES '
            .implode(',', $callPlaceholders);
        try {
            $sth = $this->_db->prepare($sqlCalls);
            $ok = $sth->execute($callParams);
        } catch (Exception $e) {
            $this->errMsg = _tr('On number insert').': '.$e->getMessage();
            error_log('campaign_out insert calls: '.$e->getMessage());
            return FALSE;
        }
        if (!$ok) {
            $this->errMsg = _tr('On number insert').': '.print_r($sth->errorInfo(), TRUE);
            error_log('campaign_out insert calls: '.$this->errMsg);
            return FALSE;
        }

        $firstId = (int)$this->_db->lastInsertId();
        if ($firstId <= 0) {
            $this->errMsg = _tr('On number insert').': lastInsertId unavailable';
            return FALSE;
        }

        $callIds = $this->_resolveInsertedIds($phones, $firstId);
        if (count($callIds) !== $n) {
            $this->errMsg = _tr('On number insert').': could not resolve inserted IDs';
            return FALSE;
        }

        $attrPlaceholders = array();
        $attrParams = array();
        for ($i = 0; $i < $n; $i++) {
            $idCall = $callIds[$i];
            foreach ($batch[$i]['attributes'] as $iNumColumna => $attr) {
                $attrPlaceholders[] = '(?, ?, ?, ?)';
                $attrParams[] = $idCall;
                $attrParams[] = $attr[0];
                $attrParams[] = $attr[1];
                $attrParams[] = $iNumColumna;
            }
        }

        if (count($attrPlaceholders) > 0) {
            $chunkSize = 400;
            $chunks = array_chunk($attrPlaceholders, $chunkSize);
            $paramChunks = array_chunk($attrParams, $chunkSize * 4);
            foreach ($chunks as $idx => $phChunk) {
                $sqlAttr = 'INSERT INTO call_attribute (id_call, columna, value, column_number) VALUES '
                    .implode(',', $phChunk);
                try {
                    $sthAttr = $this->_db->prepare($sqlAttr);
                    $okAttr = $sthAttr->execute($paramChunks[$idx]);
                } catch (Exception $e) {
                    $this->errMsg = _tr('On attribute insert').': '.$e->getMessage();
                    error_log('campaign_out insert attributes: '.$e->getMessage());
                    return FALSE;
                }
                if (!$okAttr) {
                    $this->errMsg = _tr('On attribute insert').': '.print_r($sthAttr->errorInfo(), TRUE);
                    error_log('campaign_out insert attributes: '.$this->errMsg);
                    return FALSE;
                }
            }
        }

        $this->_stats['inserted'] += $n;
        return TRUE;
    }
}
