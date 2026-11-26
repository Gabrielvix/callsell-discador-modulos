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
  $Id: new_campaign.php $ */

require_once "libs/paloSantoForm.class.php";
require_once "libs/paloSantoTrunk.class.php";
require_once "libs/misc.lib.php";
include_once "libs/paloSantoConfig.class.php";
include_once "libs/paloSantoGrid.class.php";

require_once "modules/agent_console/libs/issabel2.lib.php";

function _moduleContent(&$smarty, $module_name)
{
    require_once "modules/$module_name/libs/paloSantoCampaignCC.class.php";

    #incluir el archivo de idioma de acuerdo al que este seleccionado
    #si el archivo de idioma no existe incluir el idioma por defecto
    $lang=get_language();
    $script_dir=dirname($_SERVER['SCRIPT_FILENAME']);

    load_language_module($module_name);

    //include module files
    include_once "modules/$module_name/configs/default.conf.php";
    global $arrConf;

    // Se fusiona la configuración del módulo con la configuración global
    $arrConf = array_merge($arrConf, $arrConfModule);

    //folder path for custom templates
    $base_dir = dirname($_SERVER['SCRIPT_FILENAME']);
    $templates_dir = (isset($arrConf['templates_dir']))?$arrConf['templates_dir']:'themes';
    $local_templates_dir = "$base_dir/modules/$module_name/".$templates_dir.'/'.$arrConf['theme'];
    $relative_dir_rich_text = "modules/$module_name/".$templates_dir.'/'.$arrConf['theme'];
    $smarty->assign("relative_dir_rich_text", $relative_dir_rich_text);

    // Conexión a la base de datos CallCenter
    $pDB = new paloDB($arrConf['cadena_dsn']);

    checkDataBase();

    // Mostrar pantalla correspondiente
    $contenidoModulo = '';
    $sAction = 'list_campaign';
    $reqAction = getParameter('action');
    if (!is_null($reqAction) && $reqAction !== '') {
        $sAction = $reqAction;
    }
    switch ($sAction) {
    case 'new_campaign':
        $contenidoModulo = newCampaign($pDB, $smarty, $module_name, $local_templates_dir);
        break;
    case 'edit_campaign':
        $contenidoModulo = editCampaign($pDB, $smarty, $module_name, $local_templates_dir);
        break;
    case 'csv_data':
        $contenidoModulo = displayCampaignCSV($pDB, $smarty, $module_name, $local_templates_dir);
        break;
    case 'load_contacts':
        $contenidoModulo = loadCampaignContacts($pDB, $smarty, $module_name, $local_templates_dir);
        break;
    case 'list_campaign':
    default:
        $contenidoModulo = listCampaign($pDB, $smarty, $module_name, $local_templates_dir);
        break;
    }

    return $contenidoModulo;
}

function listCampaign($pDB, $smarty, $module_name, $local_templates_dir)
{
    global $arrLang;
    $arrData = array(); 
    $oCampaign = new paloSantoCampaignCC($pDB);

    if (isset($_SESSION['campaign_out_upload_stats']) && is_array($_SESSION['campaign_out_upload_stats'])) {
        $stats = $_SESSION['campaign_out_upload_stats'];
        unset($_SESSION['campaign_out_upload_stats']);
        $smarty->assign("mb_title", _tr('Message'));
        $msg = sprintf(
            _tr('Contacts processed: %d inserted, %d duplicates skipped, %d invalid, %d file duplicates'),
            isset($stats['inserted']) ? (int)$stats['inserted'] : 0,
            isset($stats['skipped_duplicate']) ? (int)$stats['skipped_duplicate'] : 0,
            isset($stats['skipped_invalid']) ? (int)$stats['skipped_invalid'] : 0,
            isset($stats['skipped_file_dup']) ? (int)$stats['skipped_file_dup'] : 0
        );
        if (!empty($stats['removed_existing'])) {
            $msg .= ' '.sprintf(
                _tr('Removed %d previous contacts. Campaign reactivated.'),
                (int)$stats['removed_existing']
            );
        }
        $smarty->assign("mb_message", $msg);
    }

    // Recoger ID de campaña para operación
    $id_campaign = NULL;
    if (isset($_POST['id_campaign']) && ctype_digit($_POST['id_campaign']))
        $id_campaign = $_POST['id_campaign'];

    // Revisar si se debe de borrar una campaña elegida
    if (isset($_POST['delete']) && !is_null($id_campaign)) {
        if($oCampaign->delete_campaign($id_campaign)) {
            $smarty->assign("mb_title",_tr('Message'));
            $smarty->assign("mb_message", _tr('Campaign was deleted successfully'));
        } else {
            $msg_error = ($oCampaign->errMsg!="") ? "<br/>".$oCampaign->errMsg:"";
            $smarty->assign("mb_title", _tr('Delete Error'));
            $smarty->assign("mb_message", _tr('Error when deleting the Campaign').$msg_error);
        }
    }

    // Activar o desactivar campañas elegidas
    if (isset($_POST['change_status']) && !is_null($id_campaign)){
        if($_POST['status_campaing_sel']=='activate'){
            if(!$oCampaign->activar_campaign($id_campaign, 'A')) {
                $smarty->assign("mb_title", _tr('Activate Error'));
                $smarty->assign("mb_message", _tr('Error when Activating the Campaign').': '.$oCampaign->errMsg);
            } else {
                if (!campaignHasEligibleAgents($pDB, $id_campaign)) {
                    $pDB->genQuery(
                        "UPDATE campaign SET estatus = 'I', auto_paused_no_agent = 1 WHERE id = ?",
                        array($id_campaign)
                    );
                    $smarty->assign("mb_title", _tr('Activate Error'));
                    $smarty->assign("mb_message", _tr('Campaign was auto-paused because there are no available logged-in agents.'));
                }
            }
        }elseif($_POST['status_campaing_sel']=='deactivate'){
            if(!$oCampaign->activar_campaign($id_campaign, 'I')) {
                $smarty->assign("mb_title", _tr('Desactivate Error'));
                $smarty->assign("mb_message", _tr('Error when desactivating the Campaign').': '.$oCampaign->errMsg);
            }
        }
    }

    // Validar el filtro por estado de actividad de la campaña
    $estados = array(
        "all" => _tr("All"),
        "A" => _tr("Active"),
        "T" => _tr("Finish"),
        "I" => _tr("Inactive")
    );
    $sEstado = 'all';

     // Filter Custom
    $smarty->assign(array(
        "Filter"    =>  _tr("Filter"),
    ));

    $arrFormElements = array(
        "camp_name" => array("LABEL"                  => _tr("Nome"),
                            "REQUIRED"               => "no",
                            "INPUT_TYPE"             => "TEXT",
                            "INPUT_EXTRA_PARAM"      => "",
                            "VALIDATION_TYPE"        => "ereg",
                            "VALIDATION_EXTRA_PARAM" => "^[\*|[:alnum:]@_\.,\/\-]+$"),
        "cbo_estado"  => array("LABEL"                  => _tr("Status"),
                            "REQUIRED"               => "no",
                            "INPUT_TYPE"             => "SELECT",
                            "INPUT_EXTRA_PARAM"      => $estados,
                            "VALIDATION_TYPE"        => "text",
                            "VALIDATION_EXTRA_PARAM" => "")
        );

    $oFilterForm = new paloForm($smarty, $arrFormElements);

    $paramFiltroBase = $paramFiltro = array(
        'camp_name' => '',
        'cbo_estado'        => 'all'
    );

    if (isset($_GET['cbo_estado']) && isset($estados[$_GET['cbo_estado']])) {
        $sEstado = $_GET['cbo_estado'];
    }
    if (isset($_POST['cbo_estado']) && isset($estados[$_POST['cbo_estado']])) {
        $sEstado = $_POST['cbo_estado'];
    }

    foreach (array_keys($paramFiltro) as $k) {
        if (!is_null(getParameter($k))){
            $paramFiltro[$k] = getParameter($k);
        }
    }
    

    $valueCampName = $arrFormElements['camp_name']["INPUT_EXTRA_PARAM"][$paramFiltro['camp_name']];
    $valueStatus = $arrFormElements['cbo_estado']["INPUT_EXTRA_PARAM"][$paramFiltro['cbo_estado']];


    // para el pagineo
    $arrCampaign = $oCampaign->getCampaigns(NULL, NULL, NULL, $sEstado,$paramFiltro['camp_name']);
    $oGrid = new paloSantoGrid($smarty);
    $oGrid->setLimit(50);
    $oGrid->setTotal(count($arrCampaign));
    $offset = $oGrid->calculateOffset();
    $arrCampaign = array_slice($arrCampaign, $offset, $oGrid->getLimit());

    $url = construirURL(
        array('menu' => $module_name, 'cbo_estado' => $sEstado, 'camp_name' => $paramFiltro['camp_name']),
        array('nav', 'start'));

    if (is_array($arrCampaign)) {
        foreach($arrCampaign as $campaign) {
            $allnumbers = (int)$oCampaign->countCampaignNumbers($campaign['id']);
            $dncNumbers = (int)$oCampaign->countCampaignDncNumbers($campaign['id']);
            $dialableNumbers = max(0, $allnumbers - $dncNumbers);
            $resultNumbTotal = (int)$oCampaign->countCampNumbTotal($campaign['id']);
            $allCallSuccess = is_null($resultNumbTotal) ? 0 : $resultNumbTotal;

            $percent_answered = 0;
            if ($dialableNumbers > 0) {
                $percent_answered = min(100, ($allCallSuccess / $dialableNumbers) * 100);
            } elseif ($allnumbers > 0 && $dncNumbers > 0) {
                $percent_answered = 100;
            }

            $progressTitle = $oCampaign->format_real($percent_answered).'%';
            if ($dncNumbers > 0) {
                $progressTitle .= ' ('.$allCallSuccess.'/'.$dialableNumbers.' '._tr('dialable').', '
                    .$dncNumbers.' '._tr('Do not Call List').')';
            }

            if (isset($_GET['recycle']) && isset($_GET['id_campaign']) && $campaign['id'] == $_GET['id_campaign']) {
                if($_GET['recycle'] == 'yes'){
        
                    if($allCallSuccess > 0){
                                   
    
                        if($oCampaign->clearCalls($_GET['id_campaign'])){
                            $smarty->assign("mb_title",_tr('Reciclando'));
                            $smarty->assign("mb_message", _tr(' Todas as chamadas concluídas nesta campanha foram elimidas!')); 
                        }else{
                            $smarty->assign("mb_title",_tr('Erro '));
                            $smarty->assign("mb_message", _tr(' Não foi possível localizar chamadas concluídas nesta campanha.'));
                        }
    
                        if($oCampaign->delete_campaignrecyclo($_GET['id_campaign'])){
                            $smarty->assign("mb_title",_tr('Sucesso'));
                            $smarty->assign("mb_message", _tr(' Todas as chamadas <strong>Concluídas</strong> foram removidas da campanha.'));
                        }else{
                            $smarty->assign("mb_title",_tr('Erro'));
                            $smarty->assign("mb_message", _tr(' Não foi possível Apagar as chamadas concluídas nesta campanha.'));
                        }
                        Header("Location: ?menu=$module_name");
                    }else{
                        $smarty->assign("mb_title",_tr('Erro'));
                        $smarty->assign("mb_message", _tr(' Não foi possível reciclar, não existe chamadas completadas.'));
                    }
                    
                    
                }
            }
            
            $arrData[] = array(
                "<input class=\"button\" type=\"radio\" name=\"id_campaign\" value=\"{$campaign['id']}\" />",
                "<a href='?menu=$module_name&amp;action=edit_campaign&amp;id_campaign={$campaign['id']}'>".
                    htmlentities($campaign['name'], ENT_COMPAT, 'UTF-8').'</a>',
                $campaign['datetime_init'].' - '.$campaign['datetime_end'],
                $campaign['daytime_init'].' - '.$campaign['daytime_end'],
                ($campaign['retries'] != "") ? $campaign['retries'] : "&nbsp;",
                $allnumbers,
                $campaign['queue'],
                ($allnumbers > 0)
                    ? "<progress id='progress' style='height: 20px' max='100' value='".$percent_answered."' title='".htmlentities($progressTitle, ENT_QUOTES, 'UTF-8')."' ></progress>"
                    : "<progress id='progress' style='height: 20px' max='100' value='0'></progress>",
                ($campaign['promedio'] != "") ? number_format($campaign['promedio'],0) : "N/A",
                campaignStatusLabel($campaign['estatus']),
                "<a href='?menu=$module_name&amp;action=load_contacts&amp;id_campaign={$campaign['id']}'><i class='fa fa-cloud-upload' style='font-size: large !important;' aria-hidden='true' title='["._tr('Load Contacts')."]'></i></a> ".
                    "<a href='?menu=$module_name&amp;action=csv_data&amp;id_campaign={$campaign['id']}&amp;rawmode=yes'><i class='fa fa-cloud-download' style='font-size: large !important;' aria-hidden='true' title='["._tr('CSV Data')."]'></i></a>".
                    "<a href='/reciclar/index.php?id_campaign={$campaign['id']}&amp;recycle=yes'><i class='fa fa-recycle' style='font-size: large !important;' aria-hidden='true' title='Reciclar'></i></a>",
            );


            // $arrData[] = array(
            //     "<input class=\"button\" type=\"radio\" name=\"id_campaign\" value=\"$campaign[id]\" />",
            //     "<a href='?menu=$module_name&amp;action=edit_campaign&amp;id_campaign=".$campaign['id']."'>".
            //         htmlentities($campaign['name'], ENT_COMPAT, 'UTF-8').'</a>',
            //     $campaign['datetime_init'].' - '.$campaign['datetime_end'],
            //     $campaign['daytime_init'].' - '.$campaign['daytime_end'],
            //     ($campaign['retries'] != "") ? $campaign['retries'] : "&nbsp;",
            //     is_null($campaign['trunk']) ? '(Dialplan)' : $campaign['trunk'],
            //     $campaign['queue'],
            //     ($campaign['num_completadas'] != "") ? $campaign['num_completadas'] : "N/A",
            //     ($campaign['promedio'] != "") ? number_format($campaign['promedio'],0) : "N/A",
            //     campaignStatusLabel($campaign['estatus']),
            //     "<a href='?menu=$module_name&amp;action=load_contacts&amp;id_campaign=".$campaign['id']."'>["._tr('Load Contacts')."]</a> ".
            //         "<a href='?menu=$module_name&amp;action=csv_data&amp;id_campaign=".$campaign['id']."&amp;rawmode=yes'>["._tr('CSV Data')."]</a>",
            // );
        }
    }

    // Definición de la tabla de las campañas
    $oGrid->setTitle(_tr("Campaigns List"));
    $oGrid->setWidth("99%");
    $oGrid->setIcon("images/list.png");
    $oGrid->setURL($url);
    $oGrid->setColumns(array('', _tr('Name Campaign'), _tr('Range Date'),
        _tr('Schedule per Day'), _tr('Retries'), _tr('Trunk'), _tr('Queue'),
        _tr('Completed Calls'), _tr('Average Time'), _tr('Status'), _tr('Options')));
    $_POST['cbo_estado']=$sEstado;
    $oGrid->addFilterControl(
        _tr("Filter applied ")._tr("Status")." = ".$estados[$sEstado],
        $_POST,
        array("cbo_estado" =>'all'),
        TRUE);
    $smarty->assign(array(
        'MODULE_NAME'                   =>  $module_name,
        'LABEL_CAMPAIGN_STATE'          =>  _tr('Campaign state'),
        'estados'                       =>  $estados,
        'estado_sel'                    =>  $sEstado,
    ));

    $oGrid->addNew("?menu=$module_name&action=new_campaign", _tr('Create New Campaign'), TRUE);
    $oGrid->addLinkAction('?menu=dont_call_list', _tr('Do not Call List'), 'images/list.png');
    $oGrid->addComboAction('status_campaing_sel', _tr("Change Status"), array(
        'activate'      =>  _tr('Activate'),
        'deactivate'    =>  _tr('Desactivate'),
    ), null, 'change_status');
    $oGrid->deleteList('Are you sure you wish to delete campaign?', 'delete', _tr('Delete'));
    $oGrid->setData($arrData);
    $oGrid->showFilter($smarty->fetch("$local_templates_dir/filter-list-campaign.tpl"));
    return $oGrid->fetchGrid();
}

function campaignStatusLabel($st)
{
    switch ($st) {
    case 'A': return _tr('Active');
    case 'I': return _tr('Inactive');
    case 'T': return _tr('Finish');
    default: return '???';
    }
}

function campaignHasEligibleAgents(paloDB $pDB, $idCampaign)
{
    $idCampaign = (int)$idCampaign;
    $row = $pDB->getFirstRowQuery(
        'SELECT queue FROM campaign WHERE id = ?',
        TRUE,
        array($idCampaign)
    );
    if (!is_array($row) || !isset($row['queue']) || trim($row['queue']) === '') {
        return FALSE;
    }
    $queue = trim($row['queue']);

    require_once 'modules/agent_console/libs/paloSantoConsola.class.php';
    $availableExts = campaignGuard_getAvailableQueueExtensions($queue);
    if (count($availableExts) <= 0) {
        return FALSE;
    }

    // 1) Verificar via ECCP por fila (funciona para campanha ativa e inativa)
    $oConsola = new PaloSantoConsola();
    $estadoFilas = $oConsola->listarEstadoMonitoreoAgentes();
    $oConsola->desconectarTodo();
    if (is_array($estadoFilas) && isset($estadoFilas[$queue]) && is_array($estadoFilas[$queue])) {
        foreach ($estadoFilas[$queue] as $agentChannel => $agentState) {
            if (!is_array($agentState)) continue;
            if (!isset($agentState['agentstatus']) || $agentState['agentstatus'] !== 'online') continue;

            $ext = campaignGuard_extractExtensionFromAgentChannel(
                isset($agentState['agentchannel']) ? $agentState['agentchannel'] : $agentChannel
            );
            if (!is_null($ext) && isset($availableExts[$ext])) return TRUE;
        }
    }

    // 2) Fallback: agente ativo na tabela agent com número presente na fila
    $pdo = new PDO('mysql:host=localhost;dbname=call_center;charset=utf8', 'asterisk', 'asterisk', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
    $in = implode(',', array_fill(0, count($availableExts), '?'));
    $sql = "SELECT number FROM agent WHERE estatus = 'A' AND number IN ($in)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_keys($availableExts));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && isset($row['number'])) {
        return TRUE;
    }

    return FALSE;
}

function campaignGuard_getAvailableQueueExtensions($queue)
{
    $queue = preg_replace('/[^0-9A-Za-z_\-]/', '', $queue);
    if ($queue === '') return array();

    $cmd = "asterisk -rx ".escapeshellarg("queue show ".$queue)." 2>/dev/null";
    $output = shell_exec($cmd);
    if (!is_string($output) || $output === '') {
        return array();
    }

    $extensions = array();
    $lines = preg_split("/\r\n|\n|\r/", $output);
    foreach ($lines as $line) {
        $cleanLine = preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $line);

        $isAvailable = (
            strpos($cleanLine, '(Not in use)') !== FALSE ||
            strpos($cleanLine, '(In use)') !== FALSE ||
            strpos($cleanLine, '(Ringing)') !== FALSE ||
            strpos($cleanLine, '(Ring+Inuse)') !== FALSE
        );
        if (!$isAvailable) continue;

        if (preg_match('/Local\/(\d+)@from-queue/i', $cleanLine, $matches)) {
            $extensions[$matches[1]] = TRUE;
            continue;
        }

        if (preg_match('/^\s*(\d+)\s*\(/', $cleanLine, $matches)) {
            $extensions[$matches[1]] = TRUE;
            continue;
        }

        if (preg_match('/\((?:PJSIP|SIP|IAX2|Local)\/(\d+)/i', $cleanLine, $matches)) {
            $extensions[$matches[1]] = TRUE;
            continue;
        }
    }

    return $extensions;
}

function campaignGuard_extractExtensionFromAgentChannel($agentChannel)
{
    if (!is_string($agentChannel)) return NULL;
    $agentChannel = trim($agentChannel);
    if ($agentChannel === '') return NULL;

    if (preg_match('|^\w+/(\d+)$|', $agentChannel, $matches)) {
        return $matches[1];
    }
    if (preg_match('/(\d+)$/', $agentChannel, $matches)) {
        return $matches[1];
    }
    return NULL;
}

function newCampaign($pDB, $smarty, $module_name, $local_templates_dir)
{
    return formEditCampaign($pDB, $smarty, $module_name, $local_templates_dir, NULL);
}

function editCampaign($pDB, $smarty, $module_name, $local_templates_dir)
{
    $id_campaign = (isset($_REQUEST['id_campaign']) && ctype_digit($_REQUEST['id_campaign']))
        ? (int)$_REQUEST['id_campaign'] : NULL;
    if (is_null($id_campaign)) {
        Header("Location: ?menu=$module_name");
        return '';
    } else {
        return formEditCampaign($pDB, $smarty, $module_name, $local_templates_dir, $id_campaign);
    }
}

function formEditCampaign($pDB, $smarty, $module_name, $local_templates_dir, $id_campaign = NULL)
{
    require_once "libs/paloSantoQueue.class.php";
    require_once "modules/form_designer/libs/paloSantoDataForm.class.php";

    // Si se ha indicado cancelar, volver a listado sin hacer nada más
    if (isset($_POST['cancel'])) {
        Header("Location: ?menu=$module_name");
        return '';
    }

    $smarty->assign('FRAMEWORK_TIENE_TITULO_MODULO', existeSoporteTituloFramework());

    // Leer los datos de la campaña, si es necesario
    $arrCampaign = NULL;
    $oCamp = new paloSantoCampaignCC($pDB);
    if (!is_null($id_campaign)) {
        $arrCampaign = $oCamp->getCampaigns(null, null, $id_campaign);
        if (!is_array($arrCampaign) || count($arrCampaign) == 0) {
            $smarty->assign("mb_title", 'Unable to read campaign');
            $smarty->assign("mb_message", 'Cannot read campaign - '.$oCamp->errMsg);
            return '';
        }
    }

    // Obtener y conectarse a base de datos de FreePBX
    $pConfig = new paloConfig("/etc", "amportal.conf", "=", "[[:space:]]*=[[:space:]]*");
    $arrConfig = $pConfig->leer_configuracion(false);
    $dsn = $arrConfig['AMPDBENGINE']['valor'] . "://" .
        $arrConfig['AMPDBUSER']['valor'] . ":" .
        $arrConfig['AMPDBPASS']['valor'] . "@" .
        $arrConfig['AMPDBHOST']['valor'] . "/asterisk";
    $oDB = new paloDB($dsn);

    // Leer las troncales que se han definido en FreePBX
    $arrAllTrunks = array();
    $arrTrunks = getTrunks($oDB); //obtener la lista de trunks
    if (is_array($arrTrunks)){
        foreach($arrTrunks as $trunk) {
            $arrAllTrunks[$trunk[1]] = $trunk[1];
        }
    }

    $arrServiceClasses = getServiceClasses($oDB);

    // Leer las colas que se han definido en FreePBX, y quitar las usadas
    // en campañas entrantes.
    $arrDataQueues = array();
    $oQueue = new paloQueue($oDB);
    $arrQueues = $oQueue->getQueue();   // Todas las colas, entrantes y salientes
    if (is_array($arrQueues)) {
        $query_call_entry = "SELECT queue FROM queue_call_entry WHERE estatus = 'A'";
        $arr_call_entry = $pDB->fetchTable($query_call_entry); // Las colas entrantes
        $colasEntrantes = array();
        foreach ($arr_call_entry as $row) $colasEntrantes[] = $row[0];
        foreach($arrQueues as $rowQueue) {
            if (!in_array($rowQueue[0], $colasEntrantes))
                $arrDataQueues[$rowQueue[0]] = $rowQueue[1];
        }
    }

    $arrUrlsExternos = array(
        ''  =>  _tr('(No external URL)'),
    ) + $oCamp->getExternalUrls();

    // Cargar la información de todos los formularios creados y activos
    $oDataForm = new paloSantoDataForm($pDB);
    $arrDataForm = $oDataForm->getFormularios(NULL,'A');

    // Impedir mostrar el formulario si no se han definido colas o no
    // quedan colas libres para usar en campañas salientes.
    if (count($arrQueues) <= 0) {
        $formCampos = getFormCampaign($arrAllTrunks, $arrDataQueues, NULL, NULL, NULL);
        $oForm = new paloForm($smarty, $formCampos);
        $smarty->assign('no_queues', 1);
    } elseif (count($arrDataQueues) <= 0) {
        $formCampos = getFormCampaign($arrAllTrunks, $arrDataQueues, NULL, NULL, NULL);
        $oForm = new paloForm($smarty, $formCampos);
        $smarty->assign('no_outgoing_queues', 1);
    } elseif (count($arrDataForm) <= 0) {
        $formCampos = getFormCampaign($arrAllTrunks, $arrDataQueues, NULL, NULL, NULL);
        $oForm = new paloForm($smarty, $formCampos);
        $smarty->assign('no_forms', 1);
    } else {
        $smarty->assign('label_manage_trunks', _tr('Manage Trunks'));
        $smarty->assign('label_manage_queues', _tr('Manage Queues'));
        $smarty->assign('label_manage_forms',  _tr('Manage Forms'));
        $smarty->assign('label_manage_external_url', _tr('Manage External URLs'));

        // Definición del formulario de nueva campaña
        $smarty->assign("REQUIRED_FIELD", _tr("Required field"));
        $smarty->assign("CANCEL", _tr("Cancel"));
        $smarty->assign("SAVE", _tr("Save"));
        $smarty->assign("APPLY_CHANGES", _tr("Apply changes"));
        $smarty->assign('LABEL_CALL_FILE', _tr('Call File'));
        $smarty->assign('LABEL_CHANNEL_ZERO_DISABLE', _tr('(Leave as 0 to disable channel limit)'));
        $smarty->assign('LABEL_TRUNK_ROTATION_HINT', _tr('Select one or more trunks. Each retry will use the next trunk in order. Leave empty to use dialplan routing.'));
        $smarty->assign('LABEL_SERVICE_CLASS_HINT', _tr('Class of Service for outbound routing (prefixes and routes). When selected, the dialer uses this class dialplan and ignores campaign trunk list.'));
        $smarty->assign('LABEL_MAX_CALLS_PER_TRUNK_HINT', _tr('Maximum simultaneous calls allowed on the same trunk (1 to 50).'));
        $smarty->assign('label_manage_service_class', _tr('Manage Class of Service'));

        // Valores por omisión para primera carga
        $arrNoElegidos = array();   // Lista de selección de formularios elegibles
        $arrElegidos = array();     // Lista de selección de formularios ya elegidos
        $arrTrunksNoElegidos = array();
        $arrTrunksElegidos = array();
        $values_form = NULL;        // Selección hecha en el formulario
        $values_trunk = array();
        if (is_null($id_campaign)) {
            if (!isset($_POST['nombre'])) $_POST['nombre']='';
            if (!isset($_POST["context"]) || $_POST["context"]=="") {
                $_POST["context"] = "from-internal";
            }
            if (!isset($_POST['max_canales']) || $_POST['max_canales'] == '')
                $_POST['max_canales'] = 0;
            if (!isset($_POST['reintentos']) || $_POST['reintentos'] == '')
                $_POST['reintentos'] = 5;
            if (!isset($_POST['retry_after_seconds']) || $_POST['retry_after_seconds'] == '')
                $_POST['retry_after_seconds'] = 60;
            if (!isset($_POST['pause_if_no_available_agent']))
                $_POST['pause_if_no_available_agent'] = 'on';
            if (!isset($_POST['predictive_amd']))
                $_POST['predictive_amd'] = '';
            if (!isset($_POST['outbound_context']))
                $_POST['outbound_context'] = '';
            if (!isset($_POST['max_calls_per_trunk']) || $_POST['max_calls_per_trunk'] === '')
                $_POST['max_calls_per_trunk'] = 1;
            if (!isset($_POST['rte_script'])) $_POST['rte_script'] = '';
            if (!isset($_POST['values_form'])) $_POST['values_form'] = '';
            //$_POST['formulario']= explode(",", $_POST['values_form']);
            $values_form = explode(",", $_POST['values_form']);
            if (!isset($_POST['values_trunk'])) $_POST['values_trunk'] = '';
            $values_trunk = ($_POST['values_trunk'] === '')
                ? array()
                : explode(',', $_POST['values_trunk']);

        } else {
            if (!isset($_POST['nombre']))       $_POST['nombre']       = $arrCampaign[0]['name'];
            if (!isset($_POST['fecha_ini']))    $_POST['fecha_ini']    = date('d M Y',strtotime($arrCampaign[0]['datetime_init']));
            if (!isset($_POST['fecha_fin']))    $_POST['fecha_fin']    = date('d M Y',strtotime($arrCampaign[0]['datetime_end']));
            $arrDateTimeInit = explode(":",$arrCampaign[0]['daytime_init']);
            $arrDateTimeEnd  = explode(":",$arrCampaign[0]['daytime_end']);
            if (!isset($_POST['hora_ini_HH']))  $_POST['hora_ini_HH']  = isset($arrDateTimeInit[0])?$arrDateTimeInit[0]:"00";
            if (!isset($_POST['hora_ini_MM']))  $_POST['hora_ini_MM']  = isset($arrDateTimeInit[1])?$arrDateTimeInit[1]:"00";
            if (!isset($_POST['hora_fin_HH']))  $_POST['hora_fin_HH']  = isset($arrDateTimeEnd[0])?$arrDateTimeEnd[0]:"00";
            if (!isset($_POST['hora_fin_MM']))  $_POST['hora_fin_MM']  = isset($arrDateTimeEnd[1])?$arrDateTimeEnd[1]:"00";
            if (!isset($_POST['reintentos']))   $_POST['reintentos']   = $arrCampaign[0]['retries'];
            if (!isset($_POST['retry_after_seconds']))   $_POST['retry_after_seconds']   = isset($arrCampaign[0]['retry_after_seconds']) ? $arrCampaign[0]['retry_after_seconds'] : 60;
            if (!isset($_POST['values_trunk'])) {
                $values_trunk = $oCamp->obtenerCampaignTrunks($id_campaign);
                if (count($values_trunk) === 0 && !empty($arrCampaign[0]['trunk'])) {
                    $values_trunk = array($arrCampaign[0]['trunk']);
                }
            } else {
                $values_trunk = ($_POST['values_trunk'] === '')
                    ? array()
                    : explode(',', $_POST['values_trunk']);
            }
            if (!isset($_POST['queue']))        $_POST['queue']        = $arrCampaign[0]['queue'];
            if (!isset($_POST['context']))      $_POST['context']      = $arrCampaign[0]['context'];
            if (!isset($_POST['max_canales']))  $_POST['max_canales']  = $arrCampaign[0]['max_canales'];
            //$_POST['script'] = "";
            if (!isset($_POST['rte_script']))   $_POST['rte_script'] = $arrCampaign[0]['script'];
            //if (!isset($_POST['formulario']))           $_POST['formulario'] = "";
            //if (!isset($_POST['formularios_elegidos'])) $_POST['formularios_elegidos'] = "";
            if (!isset($_POST['values_form'])) {
                $values_form = $oCamp->obtenerCampaignForm($id_campaign);
            } else {
                $values_form = explode(",", $_POST['values_form']);
            }
            if (!isset($_POST['external_url']))        $_POST['external_url']        = $arrCampaign[0]['id_url'];
            if (!isset($_POST['external_url2']))        $_POST['external_url2']        = $arrCampaign[0]['id_url2'];
            if (!isset($_POST['external_url3']))        $_POST['external_url3']        = $arrCampaign[0]['id_url3'];
            if (!isset($_POST['pause_if_no_available_agent'])) {
                $_POST['pause_if_no_available_agent'] = (isset($arrCampaign[0]['pause_if_no_available_agent']) && (int)$arrCampaign[0]['pause_if_no_available_agent'] === 1) ? 'on' : '';
            }
            if (!isset($_POST['predictive_amd'])) {
                $_POST['predictive_amd'] = (isset($arrCampaign[0]['predictive_amd']) && (int)$arrCampaign[0]['predictive_amd'] === 1) ? 'on' : '';
            }
            if (!isset($_POST['outbound_context'])) {
                $_POST['outbound_context'] = isset($arrCampaign[0]['outbound_context']) ? $arrCampaign[0]['outbound_context'] : '';
            }
            if (!isset($_POST['max_calls_per_trunk'])) {
                $_POST['max_calls_per_trunk'] = isset($arrCampaign[0]['max_calls_per_trunk']) ? $arrCampaign[0]['max_calls_per_trunk'] : 1;
            }
        }

        // rte_script es un HTML complejo que debe de construirse con Javascript.
        $smarty->assign("rte_script", adaptar_formato_rte($_POST['rte_script']));

        // Clasificar los formularios elegidos y no elegidos
        foreach ($arrDataForm as $key => $form) {
            if (in_array($form['id'], $values_form))
                $arrElegidos[$form['id']] = $form['nombre'];
            else
                $arrNoElegidos[$form['id']] = $form['nombre'];
        }

        // Clasificar troncos: a ordem em values_trunk define a rotação por tentativa
        foreach ($values_trunk as $trunkName) {
            $trunkName = trim($trunkName);
            if ($trunkName !== '' && isset($arrAllTrunks[$trunkName])) {
                $arrTrunksElegidos[$trunkName] = $arrAllTrunks[$trunkName];
            }
        }
        foreach ($arrAllTrunks as $trunkName => $trunkLabel) {
            if (!isset($arrTrunksElegidos[$trunkName])) {
                $arrTrunksNoElegidos[$trunkName] = $trunkLabel;
            }
        }

        // Generación del objeto de formulario
        $formCampos = getFormCampaign($arrAllTrunks, $arrDataQueues,
            $arrNoElegidos, $arrElegidos, $arrUrlsExternos,
            $arrTrunksNoElegidos, $arrTrunksElegidos, $arrServiceClasses);
        $oForm = new paloForm($smarty, $formCampos);
        if (!is_null($id_campaign)) {
            $oForm->setEditMode();
            $smarty->assign('id_campaign', $id_campaign);
        }


        // En esta implementación el formulario trabaja exclusivamente en modo 'input'
        // y por lo tanto proporciona el botón 'save'
        $bDoCreate = isset($_POST['save']);
        $bDoUpdate = isset($_POST['apply_changes']);
        if ($bDoCreate || $bDoUpdate) {
            if(!$oForm->validateForm($_POST) || (!isset($_POST['rte_script']) || $_POST['rte_script']=='')) {
                // Falla la validación básica del formulario
                $smarty->assign("mb_title", _tr("Validation Error"));
                $arrErrores=$oForm->arrErroresValidacion;
                $strErrorMsg = "<b>"._tr('The following fields contain errors').":</b><br/>";
                if(is_array($arrErrores) && count($arrErrores) > 0){
                    foreach($arrErrores as $k=>$v) {
                        $strErrorMsg .= "$k, ";
                    }
                }
                if(!isset($_POST['rte_script']) || $_POST['rte_script']=='')
                    $strErrorMsg .= _tr("Script");
                $strErrorMsg .= "";
                $smarty->assign("mb_message", $strErrorMsg);
            } elseif ($_POST['max_canales'] < 0) {
                $smarty->assign("mb_title", _tr("Validation Error"));
                $smarty->assign("mb_message", _tr('At least 1 used channel must be allowed.'));
            } elseif ((int)$_POST['reintentos'] <= 0) {
                $smarty->assign("mb_title", _tr("Validation Error"));
                $smarty->assign("mb_message", _tr('Campaign must allow at least one call retry'));
            } elseif ((int)$_POST['retry_after_seconds'] < 0) {
                $smarty->assign("mb_title", _tr("Validation Error"));
                $smarty->assign("mb_message", _tr('Retry interval must be zero or a positive number'));
            } elseif (!ctype_digit((string)$_POST['max_calls_per_trunk'])
                || (int)$_POST['max_calls_per_trunk'] < 1
                || (int)$_POST['max_calls_per_trunk'] > 50) {
                $smarty->assign("mb_title", _tr("Validation Error"));
                $smarty->assign("mb_message", _tr('Max calls per trunk must be between 1 and 50'));
            } else {
                $time_ini = $_POST['hora_ini_HH'].":".$_POST['hora_ini_MM'];
                $time_fin = $_POST['hora_fin_HH'].":".$_POST['hora_fin_MM'];
                $iFechaIni = strtotime($_POST['fecha_ini']);
                $iFechaFin = strtotime($_POST['fecha_fin']);
                $iHoraIni =  strtotime($time_ini);
                $iHoraFin =  strtotime($time_fin);
                if ($iFechaIni == -1 || $iFechaIni === FALSE) {
                    $smarty->assign("mb_title", _tr("Validation Error"));
                    $smarty->assign("mb_message", _tr('Unable to parse start date specification'));
                } elseif ($iFechaFin == -1 || $iFechaFin === FALSE) {
                    $smarty->assign("mb_title", _tr("Validation Error"));
                    $smarty->assign("mb_message", _tr('Unable to parse end date specification'));
                } elseif ($iHoraIni == -1 || $iHoraIni === FALSE) {
                    $smarty->assign("mb_title", _tr("Validation Error"));
                    $smarty->assign("mb_message", _tr('Unable to parse start time specification'));
                } elseif ($iHoraFin == -1 || $iHoraFin === FALSE) {
                    $smarty->assign("mb_title", _tr("Validation Error"));
                    $smarty->assign("mb_message", _tr('Unable to parse end time specification'));
                } else {
                    $sPrimaryTrunk = '';
                    if (isset($_POST['values_trunk']) && trim($_POST['values_trunk']) !== '') {
                        $trunkParts = explode(',', $_POST['values_trunk']);
                        $sPrimaryTrunk = trim($trunkParts[0]);
                    }

                    $pDB->beginTransaction();
                    $bExito = TRUE;
                    if ($bDoCreate) {
                        $id_campaign = $oCamp->createEmptyCampaign(
                            $_POST['nombre'],
                            $_POST['max_canales'],
                            $_POST['reintentos'],
                            $sPrimaryTrunk,
                            $_POST['context'],
                            $_POST['queue'],
                            date('Y-m-d', $iFechaIni),
                            date('Y-m-d', $iFechaFin),
                            $time_ini,
                            $time_fin,
                            $_POST['rte_script'],
                            ($_POST['external_url'] == '') ? NULL : (int)$_POST['external_url'],
                            ($_POST['external_url2'] == '') ? NULL : (int)$_POST['external_url2'],
                            ($_POST['external_url3'] == '') ? NULL : (int)$_POST['external_url3'],
                            (int)$_POST['retry_after_seconds'],
                            isset($_POST['pause_if_no_available_agent']),
                            false,
                            isset($_POST['predictive_amd']),
                            $_POST['outbound_context'],
                            (int)$_POST['max_calls_per_trunk']);
                        if (is_null($id_campaign)) $bExito = FALSE;
                    } elseif ($bDoUpdate) {
                        $bExito = $oCamp->updateCampaign(
                            $id_campaign,
                            $_POST['nombre'],
                            $_POST['max_canales'],
                            $_POST['reintentos'],
                            $sPrimaryTrunk,
                            $_POST['context'],
                            $_POST['queue'],
                            date('Y-m-d', $iFechaIni),
                            date('Y-m-d', $iFechaFin),
                            $time_ini,
                            $time_fin,
                            $_POST['rte_script'],
                            ($_POST['external_url'] == '') ? NULL : (int)$_POST['external_url'],
                            ($_POST['external_url2'] == '') ? NULL : (int)$_POST['external_url2'],
                            ($_POST['external_url3'] == '') ? NULL : (int)$_POST['external_url3'],
                            (int)$_POST['retry_after_seconds'],
                            isset($_POST['pause_if_no_available_agent']),
                            false,
                            isset($_POST['predictive_amd']),
                            $_POST['outbound_context'],
                            (int)$_POST['max_calls_per_trunk']);
                    }

                    // Introducir o actualizar formularios
                    if ($bExito && isset($_POST['values_form'])) {
                        if ($bDoCreate) {
                            $bExito = $oCamp->addCampaignForm($id_campaign, $_POST['values_form']);
                        } elseif ($bDoUpdate) {
                            $bExito = $oCamp->updateCampaignForm($id_campaign, $_POST['values_form']);
                        }
                    }

                    if ($bExito && isset($_POST['values_trunk'])) {
                        $bExito = $oCamp->updateCampaignTrunks($id_campaign, $_POST['values_trunk']);
                    }

                    if ($bExito && $bDoCreate) {
                        /* La campaña se crea vacía e inactiva para tener la
                         * oportunidad de llenar contactos antes de activarla.
                         */
                        $bExito = $oCamp->activar_campaign($id_campaign, 'I');
                    }

                    // Confirmar o deshacer la transacción según sea apropiado
                    if ($bExito) {
                        $pDB->commit();
                        Header("Location: ?menu=$module_name");
                        return '';
                    } else {
                        $pDB->rollBack();
                        $smarty->assign("mb_title", _tr("Validation Error"));
                        $smarty->assign("mb_message", $oCamp->errMsg);
                    }
                }
            }
        }
    }

    $smarty->assign('icon', 'images/kfaxview.png');
    $contenidoModulo = $oForm->fetchForm(
        "$local_templates_dir/new.tpl",
        is_null($id_campaign) ? _tr("New Campaign") : _tr("Edit Campaign").' "'.$_POST['nombre'].'"',
        $_POST);
    return $contenidoModulo;
}

function loadCampaignContacts($pDB, $smarty, $module_name, $local_templates_dir)
{
    require_once "modules/$module_name/libs/paloContactInsert.class.php";

    $id_campaign = (isset($_REQUEST['id_campaign']) && ctype_digit($_REQUEST['id_campaign']))
        ? (int)$_REQUEST['id_campaign'] : NULL;
    if (is_null($id_campaign)) {
        Header("Location: ?menu=$module_name");
        return '';
    }

    // Si se ha indicado cancelar, volver a listado sin hacer nada más
    if (isset($_POST['cancel'])) {
        Header("Location: ?menu=$module_name");
        return '';
    }

    // Leer los datos de la campaña, si es necesario
    $oCamp = new paloSantoCampaignCC($pDB);
    $arrCampaign = $oCamp->getCampaigns(null, null, $id_campaign);
    if (!is_array($arrCampaign) || count($arrCampaign) == 0) {
        $smarty->assign("mb_title", 'Unable to read campaign');
        $smarty->assign("mb_message", 'Cannot read campaign - '.$oCamp->errMsg);
        return '';
    }
    $smarty->assign(array(
        'id_campaign'                   =>  $id_campaign,
        'FRAMEWORK_TIENE_TITULO_MODULO' =>  existeSoporteTituloFramework(),
        'REQUIRED_FIELD'                =>  _tr("Required field"),
        'CANCEL'                        =>  _tr("Cancel"),
        'SAVE'                          =>  _tr("Save"),
        'LBL_OPTIONS_UPLOADER'          =>  _tr('Options for').': ',
        'LBL_UPLOADERS'                 =>  _tr('Available uploaders'),
        'icon'                          =>  'images/kfaxview.png',
    ));

    // Construir lista de todos los cargadores conocidos
    $listuploaders = array();
    $uploadersdir = "modules/$module_name/uploaders";
    foreach (scandir("$uploadersdir/") as $uploader) {
        if ($uploader != '.' && $uploader != '..' && is_dir("$uploadersdir/$uploader")) {
            $listuploaders[$uploader] = $uploader;
        }
    }

    // Carga de todas las funciones auxiliares de los diálogos
    foreach ($listuploaders as $uploader) {
        if (file_exists("modules/$module_name/uploaders/$uploader/index.php")) {
            if (file_exists("modules/$module_name/uploaders/$uploader/lang/en.lang"))
                load_language_module("$module_name/uploaders/$uploader");
            require_once "modules/$module_name/uploaders/$uploader/index.php";
        }
    }

    $oForm = new paloForm($smarty, array(
        'uploader'          =>  array(
            'LABEL'                     =>  _tr('Available uploaders'),
            'REQUIRED'                  =>  'yes',
            'INPUT_TYPE'                =>  'SELECT',
            'INPUT_EXTRA_PARAM'         =>  $listuploaders,
            'VALIDATION_TYPE'           =>  'text',
            'VALIDATION_EXTRA_PARAM'    =>  '',
            'ONCHANGE'                  =>  'submit();',
        ),
    ));

    $selected_uploader = isset($_REQUEST['uploader']) ? $_REQUEST['uploader'] : 'Spreadsheet';
    if (!in_array($selected_uploader, $listuploaders)) $selected_uploader = 'CSV';

    $classname = 'Uploader_'.$selected_uploader;
    $method = (isset($_REQUEST['uploader_action']) && method_exists($classname, 'handleJSON_'.$_REQUEST['uploader_action']))
        ? 'handleJSON_'.$_REQUEST['uploader_action'] : 'main';
    $h = array($classname, $method);
    $r = call_user_func($h, $module_name, $smarty, realpath($local_templates_dir.'/../../uploaders/'.$selected_uploader.'/tpl'), $pDB);
    if ($method != 'main') return $r;

    $smarty->assign('CONTENT_UPLOADER', $r);
    $smarty->assign('LBL_OPTIONS_UPLOADER', _tr('Options for').': '.htmlentities($selected_uploader, ENT_COMPAT, 'UTF-8'));
    return $oForm->fetchForm(
        "$local_templates_dir/load_contacts.tpl",
        _tr("Load Contacts for Campaign").': '.$arrCampaign[0]['name'],
        $_POST);
}

function getFormCampaign($arrDataTrunks, $arrDataQueues, $arrSelectForm,
    $arrSelectFormElegidos, $arrUrlsExternos, $arrTrunksNoElegidos = NULL,
    $arrTrunksElegidos = NULL, $arrServiceClasses = NULL)
{
    if (is_null($arrTrunksNoElegidos)) $arrTrunksNoElegidos = $arrDataTrunks;
    if (is_null($arrTrunksElegidos)) $arrTrunksElegidos = array();
    if (is_null($arrServiceClasses)) {
        $arrServiceClasses = array('' => _tr('(Use from-internal — default outbound routes)'));
    }
    $horas = array();
    $i = 0;
    for( $i=-1;$i<24;$i++)
    {
        if($i == -1)     $horas["HH"] = "HH";
        else if($i < 10) $horas["0$i"] = '0'.$i;
        else             $horas[$i] = $i;
    }

    $minutos = array();
    $i = 0;
    for( $i=-1;$i<60;$i++)
    {
        if($i == -1)     $minutos["MM"] = "MM";
        else if($i < 10) $minutos["0$i"] = '0'.$i;
        else             $minutos[$i] = $i;
    }

    $formCampos = array(
        'nombre'    =>    array(
            "LABEL"                => _tr("Name Campaign"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => "",
        ),

        'tronco_disponivel'       => array(
            "LABEL"                  => _tr("Trunk"),
            "REQUIRED"               => "no",
            "INPUT_TYPE"             => "SELECT",
            "INPUT_EXTRA_PARAM"      => $arrTrunksNoElegidos,
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => "",
            "MULTIPLE"               => true,
            "SIZE"                   => "5"
        ),
        'troncos_elegidos'       => array(
            "LABEL"                  => _tr("Trunk"),
            "REQUIRED"               => "no",
            "INPUT_TYPE"             => "SELECT",
            "INPUT_EXTRA_PARAM"      => $arrTrunksElegidos,
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => "",
            "MULTIPLE"               => true,
            "SIZE"                   => "5"
        ),
        "max_canales" => array(
            "LABEL"                  => _tr('Max. used channels'),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "numeric",
            "VALIDATION_EXTRA_PARAM" => ""
        ),
        "max_calls_per_trunk" => array(
            "LABEL"                  => _tr('Max calls per trunk'),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "numeric",
            "VALIDATION_EXTRA_PARAM" => ""
        ),
        "outbound_context" => array(
            "LABEL"                  => _tr('Class of Service (outbound)'),
            "REQUIRED"               => "no",
            "INPUT_TYPE"             => "SELECT",
            "INPUT_EXTRA_PARAM"      => $arrServiceClasses,
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => ""
        ),
        "fecha_str"       => array(
            "LABEL"                  => _tr("Range Date"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => '',
            "VALIDATION_EXTRA_PARAM" => ''
        ),
        "fecha_ini"       => array(
            "LABEL"                  => _tr("Start"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "DATE",
            "INPUT_EXTRA_PARAM"      => array("TIME" => false, "FORMAT" => "%d %b %Y"),
            "VALIDATION_TYPE"        => 'ereg',
            "VALIDATION_EXTRA_PARAM" => '^[[:digit:]]{2}[[:space:]]+[[:alpha:]]{3}[[:space:]]+[[:digit:]]{4}$'
        ),
        "fecha_fin"       => array(
            "LABEL"                  => _tr("End"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "DATE",
            "INPUT_EXTRA_PARAM"      => array("TIME" => false, "FORMAT" => "%d %b %Y"),
            "VALIDATION_TYPE"        => 'ereg',
            "VALIDATION_EXTRA_PARAM" => '^[[:digit:]]{2}[[:space:]]+[[:alpha:]]{3}[[:space:]]+[[:digit:]]{4}$'
        ),
        "hora_str"       => array(
            "LABEL"                  => _tr("Schedule per Day"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "",
            "INPUT_EXTRA_PARAM"      => "",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => '',
            "VALIDATION_EXTRA_PARAM" => ''
        ),
        "hora_ini_HH"   => array(
            "LABEL"                  => _tr("Start time"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "SELECT",
            "INPUT_EXTRA_PARAM"      => $horas,
            "VALIDATION_TYPE"        => 'numeric',
            "VALIDATION_EXTRA_PARAM" => '',
         ),
        "hora_ini_MM"   => array(
            "LABEL"                  => _tr("Start time"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "SELECT",
            "INPUT_EXTRA_PARAM"      => $minutos,
            "VALIDATION_TYPE"        => 'numeric',
            "VALIDATION_EXTRA_PARAM" => '',
         ),
         "hora_fin_HH"   => array(
            "LABEL"                  => _tr("End time"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "SELECT",
            "INPUT_EXTRA_PARAM"      => $horas,
            "VALIDATION_TYPE"        => 'numeric',
            "VALIDATION_EXTRA_PARAM" => '',
         ),
         "hora_fin_MM"   => array(
            "LABEL"                  => _tr("End time"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "SELECT",
            "INPUT_EXTRA_PARAM"      => $minutos,
            "VALIDATION_TYPE"        => 'numeric',
            "VALIDATION_EXTRA_PARAM" => '',
         ),
         'formulario'       => array(
            "LABEL"                  => _tr("Form"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "SELECT",
            "INPUT_EXTRA_PARAM"      => $arrSelectForm,
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => "",
            "MULTIPLE"               => true,
            "SIZE"                   => "5"
        ),
        'formularios_elegidos'       => array(
            "LABEL"                  => _tr("Form"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "SELECT",
            "INPUT_EXTRA_PARAM"      => $arrSelectFormElegidos,
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => "",
            "MULTIPLE"               => true,
            "SIZE"                   => "5"
        ),
        "reintentos" => array(
            "LABEL"                  => _tr("Retries"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "numeric",
            "VALIDATION_EXTRA_PARAM" => ""
        ),
        "retry_after_seconds" => array(
            "LABEL"                  => _tr("Retry interval (seconds)"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "numeric",
            "VALIDATION_EXTRA_PARAM" => ""
        ),
        "pause_if_no_available_agent" => array(
            "LABEL"                  => _tr("Auto-pause campaign without available agents"),
            "REQUIRED"               => "no",
            "INPUT_TYPE"             => "CHECKBOX",
            "INPUT_EXTRA_PARAM"      => array(""),
            "VALIDATION_TYPE"        => "",
            "VALIDATION_EXTRA_PARAM" => ""
        ),
        "predictive_amd" => array(
            "LABEL"                  => _tr("Predictive AMD dialing"),
            "REQUIRED"               => "no",
            "INPUT_TYPE"             => "CHECKBOX",
            "INPUT_EXTRA_PARAM"      => array(""),
            "VALIDATION_TYPE"        => "",
            "VALIDATION_EXTRA_PARAM" => ""
        ),
        "context" => array(
            "LABEL"                  => _tr("Context"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "",
            "VALIDATION_EXTRA_PARAM" => ""
        ),
        "queue" => array(
            "LABEL"                  => _tr("Queue"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "SELECT",
            "INPUT_EXTRA_PARAM"      => $arrDataQueues,
            "VALIDATION_TYPE"        => "numeric",
            "VALIDATION_EXTRA_PARAM" => ""
        ),
        "script" => array(
            "LABEL"                  => _tr("Script"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => ""
        ),
        'external_url'       => array(
            "LABEL"                  => _tr("External URLs"),
            "REQUIRED"               => "no",
            "INPUT_TYPE"             => "SELECT",
            "INPUT_EXTRA_PARAM"      => $arrUrlsExternos,
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => "",
        ),
    );

    return $formCampos;
}

function getServiceClasses($oDB)
{
    $arr = array('' => _tr('(Use from-internal — default outbound routes)'));

    // Classes de serviço criadas pelo admin ficam em customcontexts_contexts.
    // customcontexts_contexts_list contém apenas contextos internos do sistema.
    $tables = $oDB->fetchTable("SHOW TABLES LIKE 'customcontexts_contexts'", TRUE);
    if (!is_array($tables) || count($tables) === 0) {
        return $arr;
    }

    $rows = $oDB->fetchTable(
        'SELECT context, description FROM customcontexts_contexts ORDER BY description',
        TRUE
    );
    if (!is_array($rows)) {
        return $arr;
    }

    foreach ($rows as $row) {
        if (!isset($row['context']) || $row['context'] === '') {
            continue;
        }
        $label = isset($row['description']) && $row['description'] !== ''
            ? $row['description'].' ('.$row['context'].')'
            : $row['context'];
        $arr[$row['context']] = $label;
    }
    return $arr;
}

// TODO: validar esta funcion para verificar para qué es necesario escapar.
function adaptar_formato_rte($strText) {
    //returns safe code for preloading in the RTE
    $tmpString = $strText;

    //convert all types of single quotes
    $tmpString = str_replace(chr(145), chr(39), $tmpString);
    $tmpString = str_replace(chr(146), chr(39), $tmpString);
    $tmpString = str_replace("'", "&#39;", $tmpString);

    //convert all types of double quotes
    $tmpString = str_replace(chr(147), chr(34), $tmpString);
    $tmpString = str_replace(chr(148), chr(34), $tmpString);
//  $tmpString = str_replace("\"", "\"", $tmpString);

    //replace carriage returns & line feeds
    $tmpString = str_replace(chr(10), " ", $tmpString);
    $tmpString = str_replace(chr(13), " ", $tmpString);

        //replace comillas dobles por una
        $tmpString = str_replace("\"", "'", $tmpString);

    return $tmpString;
}

function csv_replace($s)
{
    return ($s == '') ? '""' : '"'.str_replace('"',"'", $s).'"';
}

function displayCampaignCSV($pDB, $smarty, $module_name, $local_templates_dir)
{
    $sDatosCSV = '';

    $id_campaign = NULL;
    if (isset($_GET['id_campaign']) && preg_match('/^[[:digit:]]+$/', $_GET['id_campaign']))
        $id_campaign = $_GET['id_campaign'];
    if (is_null($id_campaign)) {
        Header("Location: ?menu=$module_name");
        return '';
    }

    // Se puede tardar mucho tiempo en la descarga
    ini_set('max_execution_time', 3600);

    // Leer los datos de la campaña, si es necesario
    $oCamp = new paloSantoCampaignCC($pDB);
    $arrCampaign = $oCamp->getCampaigns(null, null, $id_campaign);
    if (!is_array($arrCampaign) || count($arrCampaign) == 0) {
        $smarty->assign("mb_title", 'Unable to read campaign');
        print 'Cannot read campaign - '.$oCamp->errMsg;
        return '';
    }

    $errMsg = NULL;
    $datosCampania =& $oCamp->getCompletedCampaignData($id_campaign);
    if (is_null($datosCampania)) {
        print $oCamp->errMsg;
    } else {
        header("Cache-Control: private");
        header("Pragma: cache");
        header('Content-Type: text/csv; charset=UTF-8; header=present');
        header("Content-disposition: attachment; filename=\"".$arrCampaign[0]['name'].".csv\"");

        if (count($datosCampania['BASE']['DATA']) <= 0) {
            $sDatosCSV = "No Data Found\r\n";
        } else {
            // Cabeceras del archivo CSV. Se omite la primera etiqueta 'id_call'
            $lineaCSV = array();
            $lineaEspaciador = array();
            $baseLabels = $datosCampania['BASE']['LABEL'];
            array_shift($baseLabels);
            $lineaCSV = array_merge($lineaCSV, array_map('csv_replace', $baseLabels));
            $lineaEspaciador = array_fill(0, count($baseLabels), '""');
            foreach (array_keys($datosCampania['FORMS']) as $id_form) {
                $lineaCSV = array_merge($lineaCSV, array_map('csv_replace', $datosCampania['FORMS'][$id_form]['LABEL']));
                $lineaEspaciador = array_merge(
                    $lineaEspaciador,
                    array_fill(0, count($datosCampania['FORMS'][$id_form]['LABEL']), '"FORMULARIO"')); // TODO: internacionalizar
            }
            $sDatosCSV .= join(',', $lineaEspaciador)."\r\n";
            $sDatosCSV .= join(',', $lineaCSV)."\r\n";

            // Datos del archivo CSV
            foreach ($datosCampania['BASE']['DATA'] as $tuplaDatos) {
                $lineaCSV = array();

                // Datos base de la campaña. Se recoge el primer elemento para id.
                $id_call = array_shift($tuplaDatos);
                $lineaCSV = array_merge($lineaCSV, array_map('csv_replace', $tuplaDatos));

                // Datos de los formularios de la campaña
                foreach (array_keys($datosCampania['FORMS']) as $id_form) {
                    $dataList = NULL;
                    if (isset($datosCampania['FORMS'][$id_form]['DATA'][$id_call])) {
                        $dataList = $datosCampania['FORMS'][$id_form]['DATA'][$id_call];
                    } else {
                        $dataList = array_fill(0, count($datosCampania['FORMS'][$id_form]['LABEL']), NULL);
                    }
                    $lineaCSV = array_merge($lineaCSV, array_map('csv_replace', $dataList));
                }

                $sDatosCSV .= join(',', $lineaCSV)."\r\n";
            }
        }
    }

    return $sDatosCSV;
}

?>
