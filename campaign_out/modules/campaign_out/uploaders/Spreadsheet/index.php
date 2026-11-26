<?php

require_once dirname(__FILE__).'/libs/SpreadsheetReader.php';
require_once dirname(__FILE__).'/libs/CnpjValidator.php';
require_once dirname(__FILE__).'/../../libs/paloContactInsert.class.php';
require_once dirname(__FILE__).'/../../../../libs/JSON.php';

class Uploader_Spreadsheet
{
    private static function _tmpDir()
    {
        $dir = dirname(__FILE__).'/../../tmp/uploads';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (is_dir($dir) && is_writable(dirname($dir))) {
            @chmod($dir, 0755);
        }
        return $dir;
    }

    static function main($module_name, $smarty, $local_templates_dir, $pDB)
    {
        $smarty->assign(array(
            'UPLOAD_MODULE'     => $module_name,
            'UPLOAD_WIZARD_JS'  => "modules/$module_name/uploaders/Spreadsheet/js/upload_wizard.js",
            'LBL_STEP_UPLOAD'   => _tr('Step 1: Upload file'),
            'LBL_STEP_MAP'      => _tr('Step 2: Map columns'),
            'LBL_STEP_CONFIRM'  => _tr('Step 3: Confirm import'),
            'LBL_SELECT_FILE'   => _tr('Spreadsheet file'),
            'LBL_ENCODING'      => _tr('Call File Encoding'),
            'LBL_HAS_HEADER'    => _tr('First row is header'),
            'LBL_PHONE_COLUMN'  => _tr('Phone column'),
            'LBL_IGNORE'        => _tr('Ignore'),
            'LBL_EXTRA_FIELD'   => _tr('Extra field for agent'),
            'LBL_PREVIEW'       => _tr('Preview'),
            'LBL_VALIDATE'      => _tr('Validate'),
            'LBL_IMPORT'        => _tr('Import contacts'),
            'LBL_BACK'          => _tr('Back'),
            'LBL_MAP_PHONE'     => _tr('Phone (required)'),
            'LBL_MAP_CNPJ'      => _tr('CNPJ (required)'),
            'LBL_MAP_NAME'      => _tr('Contact name'),
            'LBL_ADD_LD_PREFIX' => _tr('Add 0 for long distance'),
            'LBL_LOCAL_DDD'     => _tr('Local area code (DDD)'),
            'LBL_ADD_LD_HINT'   => _tr('Long distance prefix hint'),
            'LBL_LD_OPTIONAL'   => _tr('Long distance optional note'),
            'LBL_PREVIEW_DIAL'  => _tr('Dial preview'),
            'LBL_PREVIEW_DIAL_HINT' => _tr('Dial preview hint'),
            'LBL_REPLACE_CONTACTS' => _tr('Replace all campaign contacts'),
            'LBL_REPLACE_HINT'   => _tr('Replace contacts hint'),
        ));
        return $smarty->fetch($local_templates_dir.'/load_contacts_spreadsheet.tpl');
    }

    static function handleJSON_preview($module_name, $smarty, $local_templates_dir, $pDB)
    {
        return self::_jsonResponse(self::_actionPreview($pDB));
    }

    static function handleJSON_validate($module_name, $smarty, $local_templates_dir, $pDB)
    {
        return self::_jsonResponse(self::_actionValidate($pDB));
    }

    static function handleJSON_import($module_name, $smarty, $local_templates_dir, $pDB)
    {
        return self::_jsonResponse(self::_actionImport($pDB, $module_name));
    }

    private static function _jsonResponse($payload)
    {
        $json = new Services_JSON();
        header('Content-Type: application/json; charset=UTF-8');
        return $json->encode($payload);
    }

    private static function _actionPreview($pDB)
    {
        if (empty($_FILES['phonefile']['tmp_name'])) {
            return array('status' => 'error', 'message' => _tr('Call file not specified or failed to be uploaded'));
        }

        require_once 'libs/paloSantoUploadGuard.class.php';
        $guard = paloSantoUploadGuard::validateUploadedFile($_FILES['phonefile'], array(
            'allowed_extensions' => array('csv', 'txt', 'xlsx', 'xls'),
            'max_bytes' => 80 * 1024 * 1024,
        ));
        if (!$guard['ok']) {
            return array('status' => 'error', 'message' => $guard['error']);
        }

        $encoding = isset($_POST['encoding']) ? $_POST['encoding'] : 'UTF-8';
        if (!in_array($encoding, mb_list_encodings())) {
            $encoding = 'UTF-8';
        }

        $token = self::_storeUpload($_FILES['phonefile']);
        if (!$token) {
            return array('status' => 'error', 'message' => _tr('Failed to store uploaded file'));
        }

        $reader = new SpreadsheetReader();
        $metaPath = self::_metaPath($token);
        $filePath = self::_filePath($token);
        $meta = self::_readMeta($token);
        $preview = $reader->readPreview(
            $filePath,
            $encoding,
            10,
            isset($meta['extension']) ? $meta['extension'] : null
        );
        if ($preview === false) {
            self::_cleanupToken($token);
            return array('status' => 'error', 'message' => $reader->errMsg);
        }

        $meta['encoding'] = $encoding;
        $meta['has_header'] = !empty($_POST['has_header']) || $preview['has_header'];
        file_put_contents($metaPath, json_encode($meta));

        $phoneGuess = $reader->guessPhoneColumn($preview['headers'], $preview['rows']);
        $cnpjGuess = $reader->guessCnpjColumn($preview['headers'], $preview['rows'], $phoneGuess);
        $mappingOptions = array(
            array('value' => 'ignore', 'label' => _tr('Ignore')),
            array('value' => 'phone', 'label' => _tr('Phone (required)')),
            array('value' => 'cnpj', 'label' => _tr('CNPJ (required)')),
            array('value' => 'name', 'label' => _tr('Contact name')),
            array('value' => 'extra', 'label' => _tr('Extra field for agent')),
        );

        return array(
            'status'          => 'ok',
            'token'           => $token,
            'headers'         => $preview['headers'],
            'rows'            => $preview['rows'],
            'phone_guess'     => $phoneGuess,
            'cnpj_guess'      => $cnpjGuess,
            'mapping_options' => $mappingOptions,
        );
    }

    private static function _actionValidate($pDB)
    {
        set_time_limit(0);
        ignore_user_abort(true);
        $token = isset($_POST['token']) ? $_POST['token'] : '';
        $mapping = self::_parseMapping(isset($_POST['mapping']) ? $_POST['mapping'] : '');
        if ($token === '' || !self::_tokenValid($token)) {
            return array('status' => 'error', 'message' => _tr('Upload session expired, please upload again'));
        }
        if (!isset($mapping['phone'])) {
            return array('status' => 'error', 'message' => _tr('Phone column mapping is required'));
        }
        if (!isset($mapping['cnpj'])) {
            return array('status' => 'error', 'message' => _tr('CNPJ column mapping is required'));
        }

        $importOptions = self::_parseImportOptions();
        $stats = self::_processRows($pDB, $token, $mapping, true, null, $importOptions);
        if ($stats === false) {
            return array('status' => 'error', 'message' => _tr('Cannot read uploaded file'));
        }
        return array('status' => 'ok', 'stats' => $stats);
    }

    private static function _actionImport($pDB, $module_name)
    {
        $idCampaign = isset($_REQUEST['id_campaign']) ? (int)$_REQUEST['id_campaign'] : 0;
        $token = isset($_POST['token']) ? $_POST['token'] : '';
        $mapping = self::_parseMapping(isset($_POST['mapping']) ? $_POST['mapping'] : '');

        if ($idCampaign <= 0) {
            return array('status' => 'error', 'message' => _tr('Campaign ID is not valid'));
        }
        if ($token === '' || !self::_tokenValid($token)) {
            return array('status' => 'error', 'message' => _tr('Upload session expired, please upload again'));
        }
        if (!isset($mapping['phone'])) {
            return array('status' => 'error', 'message' => _tr('Phone column mapping is required'));
        }
        if (!isset($mapping['cnpj'])) {
            return array('status' => 'error', 'message' => _tr('CNPJ column mapping is required'));
        }

        set_time_limit(0);
        ignore_user_abort(true);
        require_once dirname(__FILE__).'/../../libs/paloSantoCampaignCC.class.php';
        $oCampaign = new paloSantoCampaignCC($pDB);
        $removedExisting = $oCampaign->countCampaignContacts($idCampaign);
        if (!$oCampaign->clearCampaignContacts($idCampaign)) {
            self::_cleanupToken($token);
            return array(
                'status'  => 'error',
                'message' => $oCampaign->errMsg ? $oCampaign->errMsg : _tr('Failed to clear campaign contacts'),
            );
        }

        $importOptions = self::_parseImportOptions();
        $importOptions['replace_contacts'] = true;

        $pDB->beginTransaction();
        $stats = self::_processRows($pDB, $token, $mapping, false, $idCampaign, $importOptions);
        if ($stats === false) {
            $pDB->rollBack();
            // Mantém o token para permitir nova tentativa sem re-upload.
            $detail = isset($GLOBALS['campaign_out_last_import_error'])
                ? $GLOBALS['campaign_out_last_import_error']
                : '';
            error_log('campaign_out import failed campaign='.$idCampaign.' detail='.$detail);
            $msg = _tr('Import failed');
            if ($detail !== '') {
                $msg .= ': '.$detail;
            }
            return array('status' => 'error', 'message' => $msg);
        }
        $pDB->commit();
        $stats['removed_existing'] = $removedExisting;
        if (!$oCampaign->activar_campaign($idCampaign, 'A')) {
            $stats['reactivate_warning'] = $oCampaign->errMsg;
        }
        $_SESSION['campaign_out_upload_stats'] = $stats;
        self::_cleanupToken($token);

        return array(
            'status'       => 'ok',
            'redirect'     => "?menu=$module_name",
            'stats'        => $stats,
        );
    }

    private static function _parseDialOptions()
    {
        $localDdd = isset($_POST['local_ddd']) ? (int)$_POST['local_ddd'] : 27;
        if ($localDdd < 11 || $localDdd > 99) {
            $localDdd = 27;
        }
        return array(
            'local_ddd'     => $localDdd,
            'add_ld_prefix' => !empty($_POST['add_ld_prefix']),
        );
    }

    private static function _parseImportOptions()
    {
        $options = self::_parseDialOptions();
        // Na validação (prévia), assume substituição total — igual ao import real.
        $options['replace_contacts'] = true;
        return $options;
    }

    private static function _processRows($pDB, $token, $mapping, $dryRun, $idCampaign = null, $importOptions = null)
    {
        if (!is_array($importOptions)) {
            $importOptions = array(
                'local_ddd' => 27,
                'add_ld_prefix' => false,
                'replace_contacts' => false,
            );
        }
        $dialOptions = $importOptions;
        $meta = self::_readMeta($token);
        $encoding = isset($meta['encoding']) ? $meta['encoding'] : 'UTF-8';
        $reader = new SpreadsheetReader();
        $skipHeader = !empty($meta['has_header']);
        $data = $reader->readAll(
            self::_filePath($token),
            $encoding,
            $skipHeader,
            isset($meta['extension']) ? $meta['extension'] : null
        );
        if ($data === false) {
            $GLOBALS['campaign_out_last_import_error'] = $reader->errMsg
                ? $reader->errMsg
                : 'Cannot read uploaded file';
            return false;
        }

        $stats = array(
            'inserted'            => 0,
            'skipped_duplicate'   => 0,
            'skipped_invalid'     => 0,
            'skipped_invalid_cnpj'=> 0,
            'skipped_file_dup'    => 0,
            'prefixed_ld'         => 0,
            'removed_existing'    => 0,
            'total_rows'          => 0,
        );

        $replaceContacts = !empty($importOptions['replace_contacts']);
        $campaignIdForStats = $dryRun
            ? (int)(isset($_REQUEST['id_campaign']) ? $_REQUEST['id_campaign'] : 0)
            : (int)$idCampaign;
        if ($replaceContacts && $campaignIdForStats > 0) {
            require_once dirname(__FILE__).'/../../libs/paloSantoCampaignCC.class.php';
            $oCampaign = new paloSantoCampaignCC($pDB);
            $stats['removed_existing'] = $oCampaign->countCampaignContacts($campaignIdForStats);
        }

        $inserter = null;
        $GLOBALS['campaign_out_last_import_error'] = '';
        if (!$dryRun) {
            $inserter = new paloContactInsert($pDB, $idCampaign);
            // Contatos já foram removidos em _actionImport — evita SELECT por telefone a cada linha.
            if ($replaceContacts) {
                $inserter->setSkipDuplicateCheck(true);
            }
            if (!$inserter->beforeBatchInsert()) {
                $GLOBALS['campaign_out_last_import_error'] = $inserter->errMsg
                    ? $inserter->errMsg
                    : 'beforeBatchInsert failed';
                return false;
            }
        }

        $seenPhones = array();
        $phoneCol = (int)$mapping['phone'];
        $cnpjCol = (int)$mapping['cnpj'];
        $extraMap = isset($mapping['extra']) ? $mapping['extra'] : array();
        $nameCol = isset($mapping['name']) ? (int)$mapping['name'] : null;

        foreach ($data['rows'] as $rowNum => $row) {
            if (!isset($row[$phoneCol])) {
                continue;
            }
            $stats['total_rows']++;
            if (!isset($row[$cnpjCol]) || trim((string)$row[$cnpjCol]) === '') {
                $stats['skipped_invalid_cnpj']++;
                continue;
            }
            $cnpj = CnpjValidator::formatForStorage($row[$cnpjCol]);
            if (is_null($cnpj)) {
                $stats['skipped_invalid_cnpj']++;
                continue;
            }
            $rawPhone = $row[$phoneCol];
            $normalized = PhoneValidator::normalize($rawPhone);
            if (!empty($dialOptions['add_ld_prefix'])) {
                $withPrefix = PhoneValidator::applyOutboundPrefix(
                    $normalized,
                    $dialOptions['local_ddd'],
                    true
                );
                if ($withPrefix !== $normalized && $withPrefix !== '' && $withPrefix[0] === '0') {
                    $stats['prefixed_ld']++;
                }
            }
            $phone = PhoneValidator::formatForDial(
                $rawPhone,
                $dialOptions['local_ddd'],
                !empty($dialOptions['add_ld_prefix'])
            );
            if (is_null($phone)) {
                $stats['skipped_invalid']++;
                continue;
            }
            if (isset($seenPhones[$phone])) {
                $stats['skipped_file_dup']++;
                continue;
            }
            $seenPhones[$phone] = true;

            $attributes = array();
            $colNum = 1;
            $attributes[$colNum++] = array('CNPJ', $cnpj);
            if (!is_null($nameCol) && isset($row[$nameCol]) && trim($row[$nameCol]) !== '') {
                $attributes[$colNum++] = array(_tr('Name'), trim($row[$nameCol]));
            }
            foreach ($extraMap as $colIdx => $label) {
                if ((int)$colIdx === $cnpjCol) {
                    continue;
                }
                if (!isset($row[$colIdx])) {
                    continue;
                }
                $val = trim((string)$row[$colIdx]);
                if ($val === '') {
                    continue;
                }
                $attributes[$colNum++] = array($label, $val);
            }

            if ($dryRun) {
                if ($replaceContacts) {
                    $stats['inserted']++;
                } else {
                    $existing = $pDB->getFirstRowQuery(
                        'SELECT id FROM calls WHERE id_campaign = ? AND phone = ? LIMIT 1',
                        true,
                        array($campaignIdForStats, $phone)
                    );
                    if (is_array($existing)) {
                        $stats['skipped_duplicate']++;
                    } else {
                        $stats['inserted']++;
                    }
                }
            } else {
                $before = $inserter->getStats();
                $idCall = $inserter->insertOneContact($phone, $attributes);
                if ($idCall === null) {
                    $GLOBALS['campaign_out_last_import_error'] = $inserter->errMsg
                        ? $inserter->errMsg
                        : ('insertOneContact failed at row '.($rowNum + 1));
                    return false;
                }
                $after = $inserter->getStats();
                if ($after['inserted'] > $before['inserted']) {
                    $stats['inserted']++;
                } elseif ($after['skipped_duplicate'] > $before['skipped_duplicate']) {
                    $stats['skipped_duplicate']++;
                }
            }
        }

        if (!$dryRun && $inserter) {
            if (!$inserter->afterBatchInsert()) {
                $GLOBALS['campaign_out_last_import_error'] = $inserter->errMsg
                    ? $inserter->errMsg
                    : 'afterBatchInsert failed';
                return false;
            }
            $final = $inserter->getStats();
            $stats['inserted'] = $final['inserted'];
            $stats['skipped_duplicate'] = $final['skipped_duplicate'];
        }

        return $stats;
    }

    private static function _parseMapping($raw)
    {
        $mapping = array('extra' => array());
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            }
        }
        if (!is_array($raw)) {
            return $mapping;
        }

        $labels = array();
        if (isset($raw['mapping']) && is_array($raw['mapping'])) {
            $labels = (isset($raw['labels']) && is_array($raw['labels'])) ? $raw['labels'] : array();
            $raw = $raw['mapping'];
        } elseif (isset($raw['labels']) && is_array($raw['labels'])) {
            $labels = $raw['labels'];
        }

        foreach ($raw as $colIndex => $type) {
            if (!is_scalar($type)) {
                continue;
            }
            $type = (string)$type;
            $colIndex = (int)$colIndex;
            if ($type === 'phone') {
                $mapping['phone'] = $colIndex;
            } elseif ($type === 'cnpj') {
                $mapping['cnpj'] = $colIndex;
            } elseif ($type === 'name') {
                $mapping['name'] = $colIndex;
            } elseif ($type === 'extra') {
                $mapping['extra'][$colIndex] = _tr('Field').' '.$colIndex;
            }
        }

        foreach ($labels as $colIndex => $label) {
            $colIndex = (int)$colIndex;
            if (isset($mapping['extra'][$colIndex])) {
                $label = trim((string)$label);
                if ($label !== '') {
                    $mapping['extra'][$colIndex] = $label;
                }
            }
        }

        return $mapping;
    }

    private static function _extensionFromFilename($filename)
    {
        $ext = strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
        if (in_array($ext, array('csv', 'txt', 'xlsx', 'xls'), true)) {
            return $ext;
        }
        return 'csv';
    }

    private static function _storeUpload($fileInfo)
    {
        $token = function_exists('random_bytes')
            ? bin2hex(random_bytes(16))
            : md5(uniqid((string)mt_rand(), true));
        $extension = self::_extensionFromFilename(isset($fileInfo['name']) ? $fileInfo['name'] : '');
        $dest = self::_tmpDir().'/'.$token.'.'.$extension;
        if (!move_uploaded_file($fileInfo['tmp_name'], $dest)) {
            return false;
        }
        file_put_contents(self::_metaPath($token), json_encode(array(
            'extension'     => $extension,
            'original_name' => isset($fileInfo['name']) ? $fileInfo['name'] : '',
        )));
        return $token;
    }

    private static function _readMeta($token)
    {
        $metaPath = self::_metaPath($token);
        if (!file_exists($metaPath)) {
            return array();
        }
        $meta = json_decode(file_get_contents($metaPath), true);
        return is_array($meta) ? $meta : array();
    }

    private static function _tokenValid($token)
    {
        return (bool)preg_match('/^[a-f0-9]{32}$/', $token) && file_exists(self::_filePath($token));
    }

    private static function _filePath($token)
    {
        $meta = self::_readMeta($token);
        if (isset($meta['extension'])) {
            $path = self::_tmpDir().'/'.$token.'.'.$meta['extension'];
            if (file_exists($path)) {
                return $path;
            }
        }
        foreach (array('csv', 'txt', 'xlsx', 'xls', 'dat') as $ext) {
            $path = self::_tmpDir().'/'.$token.'.'.$ext;
            if (file_exists($path)) {
                return $path;
            }
        }
        return self::_tmpDir().'/'.$token.'.csv';
    }

    private static function _metaPath($token)
    {
        return self::_tmpDir().'/'.$token.'.json';
    }

    private static function _cleanupToken($token)
    {
        foreach (glob(self::_tmpDir().'/'.$token.'.*') as $path) {
            @unlink($path);
        }
    }

    private static function _listarCodificaciones()
    {
        return array('UTF-8' => _tr('UTF-8'), 'ISO-8859-1' => 'ISO-8859-1', 'Windows-1252' => 'Windows-1252');
    }
}
