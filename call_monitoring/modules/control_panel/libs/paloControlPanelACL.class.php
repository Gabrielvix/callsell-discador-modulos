<?php
require_once 'libs/misc.lib.php';
require_once 'libs/paloSantoDB.class.php';

class paloControlPanelACL
{
    var $errMsg = '';

    /** @var paloDB */
    private $_db;

    /** @var paloACL|null */
    private $_pACL;

    function __construct($pACL = null)
    {
        $this->_pACL = $pACL;
        $dsn = generarDSNSistema('asteriskuser', 'asterisk');
        $this->_db = new paloDB($dsn);
        if ($this->_db->errMsg != '') {
            $this->errMsg = $this->_db->errMsg;
        }
    }

    function ensureTable()
    {
        if ($this->_db === null || $this->_db->errMsg != '') {
            return false;
        }

        $sql = <<<SQL
CREATE TABLE IF NOT EXISTS pymecall_panel_acl (
    id INT(11) NOT NULL AUTO_INCREMENT,
    user VARCHAR(255) NOT NULL,
    extension VARCHAR(40) DEFAULT NULL,
    queue VARCHAR(40) DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_user (user),
    KEY idx_extension (extension),
    KEY idx_queue (queue)
) ENGINE=InnoDB DEFAULT CHARSET=utf8
SQL;

        $r = $this->_db->genQuery($sql);
        if (!$r) {
            $this->errMsg = $this->_db->errMsg;
            return $r;
        }
        $this->_ensureTrunkColumn();
        return $r;
    }

    private function _ensureTrunkColumn()
    {
        $rows = $this->_db->fetchTable("SHOW COLUMNS FROM pymecall_panel_acl LIKE 'trunk'", true);
        if (!is_array($rows) || count($rows) === 0) {
            $this->_db->genQuery(
                'ALTER TABLE pymecall_panel_acl ADD COLUMN trunk VARCHAR(80) DEFAULT NULL AFTER queue, ADD KEY idx_trunk (trunk)'
            );
        }
    }

    function isPanelAdmin($username)
    {
        if ($username === 'admin') {
            return true;
        }
        if ($this->_pACL && $this->_pACL->isUserAdministratorGroup($username) !== false) {
            return true;
        }
        if (function_exists('hasModulePrivilege')
            && hasModulePrivilege($username, 'control_panel', 'viewany')) {
            return true;
        }
        return false;
    }

    function getAllowedExtensions($username)
    {
        $this->ensureTable();
        $rows = $this->_db->fetchTable(
            'SELECT extension FROM pymecall_panel_acl WHERE user = ? AND extension IS NOT NULL AND extension <> ? ORDER BY CAST(extension AS SIGNED)',
            true,
            array($username, '')
        );
        if (!is_array($rows)) {
            $this->errMsg = $this->_db->errMsg;
            return array();
        }

        $extensions = array();
        foreach ($rows as $row) {
            $extensions[] = $row['extension'];
        }
        return $extensions;
    }

    function getAllowedQueues($username)
    {
        $this->ensureTable();
        $rows = $this->_db->fetchTable(
            'SELECT queue FROM pymecall_panel_acl WHERE user = ? AND queue IS NOT NULL AND queue <> ? ORDER BY CAST(queue AS SIGNED)',
            true,
            array($username, '')
        );
        if (!is_array($rows)) {
            $this->errMsg = $this->_db->errMsg;
            return array();
        }

        $queues = array();
        foreach ($rows as $row) {
            $queues[] = $row['queue'];
        }
        return $queues;
    }

    function getAllowedTrunks($username)
    {
        $this->ensureTable();
        $rows = $this->_db->fetchTable(
            'SELECT trunk FROM pymecall_panel_acl WHERE user = ? AND trunk IS NOT NULL AND trunk <> ? ORDER BY trunk',
            true,
            array($username, '')
        );
        if (!is_array($rows)) {
            $this->errMsg = $this->_db->errMsg;
            return array();
        }

        $trunks = array();
        foreach ($rows as $row) {
            $trunks[] = $row['trunk'];
        }
        return $trunks;
    }

    function hasAclConfigured($username)
    {
        $this->ensureTable();
        $row = $this->_db->getFirstRowQuery(
            'SELECT COUNT(*) AS total FROM pymecall_panel_acl WHERE user = ?',
            true,
            array($username)
        );
        return is_array($row) && (int)$row['total'] > 0;
    }

    /**
     * null  = sem filtro (admin vê tudo)
     * array = lista de ramais visíveis (pode ser vazia)
     */
    function getVisibleExtensions($username)
    {
        if ($this->isPanelAdmin($username)) {
            return null;
        }

        if ($this->hasAclConfigured($username)) {
            return $this->getAllowedExtensions($username);
        }

        $allowed = $this->getAllowedExtensions($username);
        if (!empty($allowed)) {
            return $allowed;
        }

        if ($this->_pACL) {
            $own = trim($this->_pACL->getUserExtension($username));
            if ($own !== '') {
                return array($own);
            }
        }

        return array();
    }

    function getVisibleQueues($username)
    {
        if ($this->isPanelAdmin($username)) {
            return null;
        }

        if ($this->hasAclConfigured($username)) {
            return $this->getAllowedQueues($username);
        }

        $allowed = $this->getAllowedQueues($username);
        if (!empty($allowed)) {
            return $allowed;
        }

        return array();
    }

    function getVisibleTrunks($username)
    {
        if ($this->isPanelAdmin($username)) {
            return null;
        }

        if ($this->hasAclConfigured($username)) {
            return $this->getAllowedTrunks($username);
        }

        return array();
    }

    function userCanAccessPanel($username)
    {
        if ($this->isPanelAdmin($username)) {
            return true;
        }
        if (!$this->hasAclConfigured($username)) {
            $extensions = $this->getVisibleExtensions($username);
            return is_array($extensions) && count($extensions) > 0;
        }
        return count($this->getAllowedExtensions($username)) > 0
            || count($this->getAllowedQueues($username)) > 0
            || count($this->getAllowedTrunks($username)) > 0;
    }

    function applyExtensionFilterToParam(&$param, $username)
    {
        $extensions = $this->getVisibleExtensions($username);
        if ($extensions === null) {
            return;
        }
        if (count($extensions) === 0) {
            $param['extension'] = '__none__';
            return;
        }
        if (count($extensions) === 1) {
            $param['extension'] = $extensions[0];
            return;
        }
        $param['extensions'] = $extensions;
    }

    function saveUserVisibility($username, array $extensions, array $queues, array $trunks = array())
    {
        $this->ensureTable();
        if ($username === '') {
            $this->errMsg = function_exists('_tr')
                ? _tr('Invalid or missing parameters')
                : 'Invalid or missing parameters';
            return false;
        }

        $extensions = array_values(array_unique(array_filter(array_map('trim', $extensions))));
        $queues = array_values(array_unique(array_filter(array_map('trim', $queues))));
        $trunks = array_values(array_unique(array_filter(array_map('trim', $trunks))));

        if (!$this->_db->genQuery('DELETE FROM pymecall_panel_acl WHERE user = ?', array($username))) {
            $this->errMsg = $this->_db->errMsg;
            return false;
        }

        foreach ($extensions as $extension) {
            if (!preg_match('/^[0-9A-Za-z#*]+$/', $extension)) {
                continue;
            }
            if (!$this->_db->genQuery(
                'INSERT INTO pymecall_panel_acl (user, extension, queue, trunk) VALUES (?, ?, NULL, NULL)',
                array($username, $extension)
            )) {
                $this->errMsg = $this->_db->errMsg;
                return false;
            }
        }

        foreach ($queues as $queue) {
            if (!preg_match('/^[0-9A-Za-z#*]+$/', $queue)) {
                continue;
            }
            if (!$this->_db->genQuery(
                'INSERT INTO pymecall_panel_acl (user, extension, queue, trunk) VALUES (?, NULL, ?, NULL)',
                array($username, $queue)
            )) {
                $this->errMsg = $this->_db->errMsg;
                return false;
            }
        }

        foreach ($trunks as $trunkId) {
            if (!preg_match('/^[0-9]+$/', $trunkId)) {
                continue;
            }
            if (!$this->_db->genQuery(
                'INSERT INTO pymecall_panel_acl (user, extension, queue, trunk) VALUES (?, NULL, NULL, ?)',
                array($username, $trunkId)
            )) {
                $this->errMsg = $this->_db->errMsg;
                return false;
            }
        }

        return true;
    }

    function listAvailableExtensions()
    {
        $rows = $this->_db->fetchTable(
            'SELECT id AS extension, description FROM devices ORDER BY CAST(id AS SIGNED)',
            true
        );
        return is_array($rows) ? $rows : array();
    }

    function listAvailableQueues()
    {
        $rows = $this->_db->fetchTable(
            'SELECT extension, descr AS description FROM queues_config ORDER BY CAST(extension AS SIGNED)',
            true
        );
        return is_array($rows) ? $rows : array();
    }

    function listAvailableTrunks()
    {
        $rows = $this->_db->fetchTable(
            "SELECT trunkid, name, outcid, channelid, " .
            "CONCAT(IF(tech='iax','IAX2',UPPER(tech)),'/',channelid) AS channel " .
            "FROM trunks WHERE LOWER(tech) <> 'dahdi' ORDER BY name",
            true
        );
        if (!is_array($rows)) {
            return array();
        }

        foreach ($rows as $k => $row) {
            $rows[$k]['channel'] = $this->_normalizeTrunkChannel($row['channel']);
            if (trim($row['outcid']) !== '') {
                $rows[$k]['label'] = $row['name'].' ('.$row['outcid'].')';
            } else {
                $rows[$k]['label'] = $row['name'];
            }
        }
        return $rows;
    }

    private function _normalizeTrunkChannel($channel)
    {
        $channel = str_replace('ZAP', 'DAHDI', $channel);
        $channel = str_replace('AMP:', '', $channel);
        $channel = str_replace('CUSTOM/', '', $channel);
        $channel = str_replace('$OUTNUM$@', '', $channel);
        return $channel;
    }
}
