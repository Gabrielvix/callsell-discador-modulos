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
require_once "libs/paloSantoConfig.class.php";
require_once '/var/lib/asterisk/agi-bin/phpagi-asmanager.php';
require_once "libs/paloSantoJSON.class.php";
require_once "libs/paloSantoDB.class.php";

$webphoneConfig = array();

define ('AGENT_CONSOLE_DEBUG_LOG', FALSE);

function _moduleContent(&$smarty, $module_name)
{
    global $arrConf;
    global $arrLang;
    global $webphoneConfig;

    require_once "modules/$module_name/libs/issabel2.lib.php";
    require_once "modules/$module_name/libs/paloSantoConsola.class.php";
    require_once "modules/$module_name/libs/paloSantoCampaignContactSearch.class.php";
    require_once "modules/$module_name/configs/default.conf.php";
    require_once "modules/$module_name/libs/JSON.php";


    $pDB = new paloDB($arrConf['issabel_dsn']['acl']);
    $pACL = new paloACL($pDB);
    $user = $_SESSION['issabel_user'];
    $extension = $pACL->getUserExtension($user);
    $webphoneConfig = _construirConfiguracionWebphone($extension);



    $asteriskVersion = array(11, 25, 3);
    $astman = new AGI_AsteriskManager();
    if ($astman->connect("127.0.0.1", 'admin', obtenerClaveAMIAdmin())) {
        $r = $astman->send_request('CoreSettings');
        if (is_array($r) && isset($r['Response']) && $r['Response'] == 'Success' && isset($r['AsteriskVersion'])) {
            $asteriskVersion = explode('.', $r['AsteriskVersion']);
        }
        $astman->disconnect();
        $astman = null;
    }

    $onlyCallback=0;
    if($asteriskVersion[0]>11) {
        $onlyCallback=1;
    }
    $smarty->assign('ONLY_CALLBACK', $onlyCallback);

    _debug("module entry: ".
        "\$_GET = ".print_r($_GET, TRUE)."\n".
        "\$_POST = ".print_r($_POST, TRUE));

    // Directorio de este módulo
    $sDirScript = dirname($_SERVER['SCRIPT_FILENAME']);

    // Se fusiona la configuración del módulo con la configuración global
    $arrConf = array_merge($arrConf, $arrConfModule);

    /* Se pide el archivo de inglés, que se elige a menos que el sistema indique
       otro idioma a usar. Así se dispone al menos de la traducción al inglés
       si el idioma elegido carece de la cadena.
     */
    load_language_module($module_name);

    // Asignación de variables comunes y directorios de plantillas
    $sDirPlantillas = (isset($arrConf['templates_dir']))
        ? $arrConf['templates_dir'] : 'themes';
    $sDirLocalPlantillas = "$sDirScript/modules/$module_name/".$sDirPlantillas.'/'.$arrConf['theme'];
    $smarty->assign("MODULE_NAME", $module_name);

    // Estado inicial de la consola del Call Center
    if (!isset($_SESSION['callcenter']) ||
        !is_array($_SESSION['callcenter']) ||
        !isset($_SESSION['callcenter']['estado_consola']))
        $_SESSION['callcenter'] = generarEstadoInicial();
    if (!isset($_SESSION['callcenter']['webphone']) || !is_array($_SESSION['callcenter']['webphone'])) {
        $_SESSION['callcenter']['webphone'] = array();
    }

    /* Al iniciar la sesión del agente, se asignan las variables elastix_agent_user y elastix_extension  */
    if ($_SESSION['callcenter']['estado_consola'] == 'logged-in') {
        // Manejo de la sesión activa del agente logoneado
        return manejarSesionActiva($module_name, $smarty, $sDirLocalPlantillas);
    } else {
        // Manejo del inicio de la sesión del agente
        return manejarLogin($module_name, $smarty, $sDirLocalPlantillas);
    }
}

function _debug($s)
{
    if (! AGENT_CONSOLE_DEBUG_LOG) return;

    $sAgent = '(unset)';
    if (isset($_SESSION['callcenter']) && isset($_SESSION['callcenter']['agente']))
        $sAgent = $_SESSION['callcenter']['agente'];
    file_put_contents('/tmp/debug-callcenter-agentconsole.txt',
        sprintf("%s %s agent=%s %s\n", $_SERVER['REMOTE_ADDR'], date('Y-m-d H:i:s'), $sAgent, $s),
        FILE_APPEND);
}

function _obtenerDatoEndpoint($dbConn, $extension, $keyword)
{
    static $tablasDisponibles = array();
    $tecnologias = array('sip', 'pjsip');
    foreach ($tecnologias as $tabla) {
        if (!isset($tablasDisponibles[$tabla])) {
            $rowTabla = $dbConn->getFirstRowQuery(
                "SHOW TABLES LIKE ?",
                FALSE,
                array($tabla)
            );
            $tablasDisponibles[$tabla] = (is_array($rowTabla) && count($rowTabla) > 0);
        }
        if (!$tablasDisponibles[$tabla]) continue;

        $row = $dbConn->getFirstRowQuery(
            "SELECT data FROM $tabla WHERE id = ? AND keyword = ?",
            TRUE,
            array($extension, $keyword)
        );
        if (is_array($row) && isset($row['data']) && $row['data'] !== '') {
            return $row['data'];
        }
    }

    return NULL;
}

function _construirConfiguracionWebphone($extension)
{
    if (is_null($extension) || $extension === '') return array();

    $dsnAsterisk = generarDSNSistema('asteriskuser', 'asterisk');
    $dbAsterisk = new paloDB($dsnAsterisk);
    if (!is_object($dbAsterisk)) return array();

    $secret = _obtenerDatoEndpoint($dbAsterisk, $extension, 'secret');
    if (is_null($secret) || $secret === '') {
        $secret = _obtenerDatoEndpoint($dbAsterisk, $extension, 'password');
    }
    if (is_null($secret) || $secret === '') return array();

    $hostHeader = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
    $host = preg_replace('/:\d+$/', '', $hostHeader);
    if ($host === '') $host = 'pabx.cnx.app.br';

    $wsScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'wss' : 'ws';
    $websocketUrl = $wsScheme.'://'.($hostHeader !== '' ? $hostHeader : $host).'/ws';

    $displayName = $extension;
    $row = $dbAsterisk->getFirstRowQuery('SELECT name FROM users WHERE extension = ?', TRUE, array($extension));
    if (is_array($row) && isset($row['name']) && trim($row['name']) !== '') {
        $displayName = $row['name'];
    }

    return array(
        'extension'     =>  $extension,
        'displayName'   =>  $displayName,
        'password'      =>  $secret,
        'realm'         =>  $host,
        'websocketUrl'  =>  $websocketUrl,
    );
}

/* Procedimiento para generar el estado inicial de la información del agente en
 * la sesión PHP.  */
function generarEstadoInicial()
{
    return array(
        /*  Estado de la consola. Los valores posibles son
            logged-out  No hay agente logoneado
            logging     Agente intenta autenticarse con la llamada
            logged-in   Agente fue autenticado y está logoneado en consola
         */
        'estado_consola'    =>  'logged-out',

        /* El número del agente que se logonea. P.ej. 8000 para el agente 8000.
         * En estado logout el agente es NULL.
         */
        'agente'            =>  NULL,

        /* El nombre del agente */
        'agente_nombre'     =>  NULL,

        /* El número de la extensión interna que se logonea al agente. En estado
           logout la extensión es NULL
         */
        'extension'         =>  NULL,

        /* El último tipo de llamada y el último ID de llamada atendida. Esto
         * permite que se pueda guardar un formulario de una llamada que ya
         * ha terminado */
        'ultimo_calltype'       =>  NULL,
        'ultimo_callid'         =>  NULL,
        'ultimo_callsurvey'     =>  NULL,
        'ultimo_campaignform'   =>  NULL,

        /* Se lleva la cuenta de la duración, en segundos, de los breaks que se
         * han iniciado y terminado durante la sesión. El posible break en curso
         * no se cuenta en break_acumulado. Pero el hecho de que hay un break
         * en curso se registra en break_iniciado por si se refresca la interfaz
         * y se encuentra que el break ha terminado. */
        'break_acumulado'       =>  0,
        'break_iniciado'        =>  NULL,
        'call_seq_counter'      =>  0,
        'active_call_seq'       =>  0,
        'webphone'              =>  array(),
    );
}

// Procedimiento para decidir qué acción tomar en el estado de login de agente
function manejarLogin($module_name, &$smarty, $sDirLocalPlantillas)
{
    $sAction = '';
    $sContenido = '';

    $sAction = getParameter('action');

    /* Si el método está entre estos, pero el estado es de login, entonces se
     * ha perdido un estado de callcenter anterior. */
    if (in_array($sAction, array('checkStatus', 'agentLogout', 'hangup',
        'break', 'unbreak', 'transfer', 'confirm_contact', 'schedule',
        'saveforms', 'getdispositions', 'savedisposition', 'refreshCallPanel'))) {
        $json = new Services_JSON();
        Header('Content-Type: application/json');
        return $json->encode(array(
            'action'    =>  'error',
            'message'   =>  _tr('(internal) Action valid only while logged-in, agent session lost or not started')));
    }

    if (!in_array($sAction, array('', 'doLogin', 'checkLogin')))
        $sAction = '';

    switch ($sAction) {
    case 'doLogin':
        $sContenido = manejarLogin_doLogin();
        break;
    case 'checkLogin':
        $sContenido = manejarLogin_checkLogin();
        break;
    default:
        $sContenido = manejarLogin_HTML($module_name, $smarty, $sDirLocalPlantillas);
        break;
    }

    return $sContenido;
}

// Mostrar el formulario donde el agente ingresa su login
function manejarLogin_HTML($module_name, &$smarty, $sDirLocalPlantillas)
{
    global $arrConf;

    _agent_console_aplicarCacheBustAssets($smarty, $module_name);

    // Acciones para mostrar el formulario, fuera de cualquier acción AJAX
    $smarty->assign(array(
        'FRAMEWORK_TIENE_TITULO_MODULO' => existeSoporteTituloFramework(),
        'icon'                          => 'modules/'.$module_name.'/images/call_center.png',
        'title'                         =>  _tr('Agent Console'),
        'WELCOME_AGENT'         =>  _tr('Welcome to Agent Console'),
        'ENTER_USER_PASSWORD'   =>  _tr('Please select your agent number and your extension'),
        'USERNAME'              =>  _tr('Agent Number'),
        'EXTENSION'             =>  _tr('Extension'),
        'CALLBACK_LOGIN'        =>  _tr('Callback Login'),
        'PASSWORD'              =>  _tr('Password'),
        'CALLBACK_EXTENSION'    =>  _tr('Callback Extension'),
        'LABEL_SUBMIT'          =>  _tr('Enter'),
        'LABEL_NOEXTENSIONS'    =>  _tr('There are no extensions available. At least one extension is required for agent login.'),
        'LABEL_NOAGENTS'        =>  _tr('There are no agents available. At least one agent is required for agent login.'),
        'ESTILO_FILA_ESTADO_LOGIN'  =>  'style="visibility: hidden; position: absolute;"',
        'REANUDAR_VERIFICACION' =>  0,
    ));

    $oPaloConsola = new PaloSantoConsola();
    $listaExtensiones = $oPaloConsola->listarExtensiones();
    $listaAgentes = $oPaloConsola->listarAgentes('static');
    $listaExtensionesCallback = $oPaloConsola->listarAgentes('dynamic');
    $oPaloConsola->desconectarTodo();
    $oPaloConsola = NULL;

    $bNoHayAgentes = (count($listaAgentes) == 0 && count($listaExtensionesCallback) == 0);
    if (count($listaAgentes) == 0) $listaAgentes[] = _tr('(no agents)');
    if (count($listaExtensionesCallback) == 0) $listaExtensionesCallback[] = _tr('(no agents)');
    $smarty->assign(array(
        'LISTA_EXTENSIONES' =>  $listaExtensiones,
        'LISTA_AGENTES'     =>  $listaAgentes,
        'LISTA_EXTENSIONES_CALLBACK'     =>  $listaExtensionesCallback,
        'NO_EXTENSIONS'     =>  (count($listaExtensiones) == 0),
        'NO_AGENTS'         =>  $bNoHayAgentes,
    ));

    // Restaurar el estado de espera en caso de que se refresque la página
    if (!is_null($_SESSION['callcenter']['agente']) &&
        !is_null($_SESSION['callcenter']['extension'])) {
        $smarty->assign(array(
            'ID_AGENT'                  =>  $_SESSION['callcenter']['agente'],
            'ID_EXTENSION'              =>  $_SESSION['callcenter']['extension'],
            'ID_EXTENSION_CALLBACK'     =>  $_SESSION['callcenter']['agente'],
            'ESTILO_FILA_ESTADO_LOGIN'  =>  'style="visibility: visible; position: none;"',
            'MSG_ESPERA'                =>  _tr('Logging agent in. Please wait...'),
            'REANUDAR_VERIFICACION'     =>  1,
        ));
    } else {
    	/* Si el usuario Issabel logoneado coincide con el número de agente de
         * la lista, se coloca este agente como opción por omisión para login.
         */
        if (isset($listaAgentes['Agent/'.$_SESSION['issabel_user']]))
            $smarty->assign('ID_AGENT', 'Agent/'.$_SESSION['issabel_user']);

        /* Si el usuario Issabel logoneado tiene una extensión y aparece en la
         * lista, se sugiere esta extension como la extensión a usar para
         * marcar. */
        $pACL = new paloACL($arrConf['issabel_dsn']['acl']);
        $idUser = $pACL->getIdUser($_SESSION['issabel_user']);
        if ($idUser !== FALSE) {
        	$tupla = $pACL->getUsers($idUser);
            if (is_array($tupla) && count($tupla) > 0) {
                $sExtension = $tupla[0][3];
                if (isset($listaExtensiones[$sExtension]))
                    $smarty->assign('ID_EXTENSION', $sExtension);

                foreach (array_keys($listaExtensionesCallback) as $k) {
                	$regs = NULL;
                    if (preg_match('|^(\w+)/(\d+)$|', $k, $regs) && $regs[2] == $sExtension)
                        $smarty->assign('ID_EXTENSION_CALLBACK', $k);
                }
            }
        }
    }
    $sContenido = $smarty->fetch("$sDirLocalPlantillas/login_agent.tpl");
    return $sContenido;
}

// Procesar requerimiento AJAX para iniciar el login del agente
function manejarLogin_doLogin()
{
    $respuesta = array(
        'status'    =>  FALSE,  // VERDADERO para éxito en iniciar timbrado
        'message'   =>  '(no message)', // Posible mensaje de error
    );
    $oPaloConsola = null;

    try {
        $oPaloConsola = new PaloSantoConsola();

        $bCallback = in_array(getParameter('callback'), array('true', 'checked'));
        if ($bCallback) {
            $sAgente = getParameter('ext_callback');
            $sPasswordCallback = getParameter('pass_callback');
            $regs = NULL;
            $sExtension = (preg_match('|^(\w+)/(\d+)$|', $sAgente, $regs)) ? $regs[2] : NULL;
        } else {
            $sAgente = getParameter('agent');
            $sExtension = getParameter('ext');
            $sPasswordCallback = NULL;
        }

        $bContinuar = TRUE;

    // Verificar que la extensión y el agente son válidos en el sistema
    $listaExtensiones = array();
    $listaAgentes = array();
    if ($bContinuar) {
        $listaExtensiones = $oPaloConsola->listarExtensiones();
        $listaAgentes = $oPaloConsola->listarAgentes();
        if (!in_array($sAgente, array_keys($listaAgentes))) {
            $bContinuar = FALSE;
            $respuesta['status'] = FALSE;
            $respuesta['message'] = _tr('Invalid agent number');
        } elseif (!in_array($sExtension, array_keys($listaExtensiones))) {
            $bContinuar = FALSE;
            $respuesta['status'] = FALSE;
            $respuesta['message'] = _tr('Invalid extension number');
        }
    }

    // Webphone é opcional: falta de secret PJSIP não pode impedir o login ECCP.
    $webphoneConfig = array();
    if ($bContinuar) {
        $webphoneConfig = _construirConfiguracionWebphone($sExtension);
    }

    // Verificar si el número de agente no está ya ocupado por otra extensión
    if ($bContinuar) {
        $agentesCandidatos = $bCallback
            ? _listarAgentesCallbackCandidatos($sAgente, $sExtension, $listaAgentes)
            : array($sAgente);
        $bInicioExitoso = FALSE;
        $sAgenteUsado = NULL;

        foreach ($agentesCandidatos as $sAgenteCandidato) {
            $oPaloConsola->desconectarTodo();
            $oPaloConsola = new PaloSantoConsola($sAgenteCandidato);

            $estado = (!$bCallback || $oPaloConsola->autenticar($sAgenteCandidato, $sPasswordCallback))
                ? $oPaloConsola->estadoAgenteLogoneado($sExtension)
                : array('estadofinal' => 'error');
            switch ($estado['estadofinal']) {
            case 'error':
            case 'mismatch':
                $respuesta['status'] = FALSE;
                $respuesta['message'] = _tr('Cannot start agent login').' - '.$oPaloConsola->errMsg;
                break;
                continue 2;
            case 'logged-out':
                // No hay canal de login. ECCP loginagent espera el número de extensión.
                $bExito = $oPaloConsola->loginAgente($sExtension);
                if (!$bExito) {
                    $respuesta['status'] = FALSE;
                    $respuesta['message'] = _tr('Cannot start agent login').' - '.$oPaloConsola->errMsg;
                    continue 2;
                }
                // En caso de éxito, se cuela al siguiente caso
            case 'logging':
            case 'logged-in':
                $sAgenteUsado = $sAgenteCandidato;
                $bInicioExitoso = TRUE;
                break 2;
            }
        }

        if ($bInicioExitoso) {
            // Ya está logoneado este agente. Se procede directamente a espera
            $_SESSION['callcenter']['estado_consola'] = 'logging';
            $_SESSION['callcenter']['agente'] = $sAgenteUsado;
            $_SESSION['callcenter']['agente_nombre'] = $listaAgentes[$sAgenteUsado];
            $_SESSION['callcenter']['extension'] = $sExtension;
            $_SESSION['callcenter']['webphone'] = $webphoneConfig;
            $respuesta['status'] = TRUE;
            $respuesta['message'] = _tr('Logging agent in. Please wait...');

            if ($estado['estadofinal'] != 'logged-in') {
                // Esperar hasta 1 segundo para evento de fallo de login.
                $sEstado = $oPaloConsola->esperarResultadoLogin();
                if ($sEstado == 'logged-in') {
                    /* El agente ha podido logonearse. Se delega el cambio de
                     * estado_consola a logged-in a la verificación de
                     * manejarLogin_checkLogin() */
                } elseif ($sEstado == 'logged-out') {
                    // El procedimiento de login ha fallado, sin causa conocida
                    $_SESSION['callcenter'] = generarEstadoInicial();
                    $respuesta['status'] = FALSE;
                    $respuesta['message'] = _tr('Agent log-in failed!');
                } elseif ($sEstado == 'error') {
                    // Ocurre un error al consultar el estado del agente
                    $_SESSION['callcenter'] = generarEstadoInicial();
                    $respuesta['status'] = FALSE;
                    $respuesta['message'] = _tr('Agent log-in failed!').' - '.$oPaloConsola->errMsg;
                }
            }
        }
        }
    } catch (Exception $e) {
        $respuesta['status'] = FALSE;
        $respuesta['message'] = _tr('Cannot start agent login').' - '.$e->getMessage();
    }

    header('Content-Type: application/json');
    echo json_encode($respuesta);
    if (isset($oPaloConsola) && is_object($oPaloConsola)) {
        $oPaloConsola->desconectarTodo();
    }
    exit();
}

function _listarAgentesCallbackCandidatos($agenteSeleccionado, $extension, $listaAgentes)
{
    $candidatos = array();
    $todos = array_keys($listaAgentes);

    if (in_array($agenteSeleccionado, $todos)) $candidatos[] = $agenteSeleccionado;
    foreach ($todos as $agente) {
        if (preg_match('|^(\w+)/(\d+)$|', $agente, $regs) && $regs[2] == $extension) {
            if (!in_array($agente, $candidatos)) $candidatos[] = $agente;
        }
    }

    return $candidatos;
}

// Procesar requerimiento AJAX para revisar el estado del proceso de login
function manejarLogin_checkLogin()
{
    $respuesta = array(
        'action'    =>  'wait', // Opciones: wait login error
        'message'   =>  '(no message)', // Posible mensaje de error
    );
    $bContinuar = TRUE;

    // Verificación rápida para saber si el canal es correcto
    $sAgente = $_SESSION['callcenter']['agente'];
    $sExtension = $_SESSION['callcenter']['extension'];
    $oPaloConsola = new PaloSantoConsola($sAgente);

    if ($bContinuar) {
        $estado = $oPaloConsola->estadoAgenteLogoneado($sExtension);
        switch ($estado['estadofinal']) {
        case 'error':
        case 'mismatch':
            // Otra extensión ya ocupa el login del agente indicado, o error
            $_SESSION['callcenter'] = generarEstadoInicial();
            $respuesta['action'] = 'error';
            $respuesta['message'] = _tr('Cannot start agent login').' - '.$oPaloConsola->errMsg.
                "ext=$sExtension agente=$sAgente";
            $bContinuar = FALSE;
            break;
        case 'logged-out':
            // No se encuentra evidencia de que se empezara el login
            $_SESSION['callcenter'] = generarEstadoInicial();
            $respuesta['action'] = 'error';
            $respuesta['message'] = _tr('Agent login process not started');
            $bContinuar = FALSE;
            break;
        case 'logging':
            $_SESSION['callcenter']['estado_consola'] = 'logging';
            $respuesta['action'] = 'wait';
            $respuesta['message'] = _tr('Logging agent in. Please wait...');
            break;
        case 'logged-in':
            // El agente ha podido logonearse. Se procede a mostrar el formulario
            $_SESSION['callcenter']['estado_consola'] = 'logged-in';
            $respuesta['action'] = 'login';
            $bContinuar = FALSE;
            break;
        }

    }

    if ($bContinuar && $respuesta['action'] == 'wait') {
        $iTimeoutPoll = $oPaloConsola->recomendarIntervaloEsperaAjax();
        $oPaloConsola->desconectarEspera();

        // Se inicia espera larga con el navegador...
        session_commit();
        set_time_limit(0);
        $iTimestampInicio = time();

        while ($bContinuar && time() - $iTimestampInicio <  $iTimeoutPoll) {

            // Verificar si el agente ya está en línea
            $sEstado = $oPaloConsola->esperarResultadoLogin();
            if ($sEstado == 'logged-in') {
                // Reiniciar la sesión para poder modificar las variables
                session_start();

                // El agente ha podido logonearse. Se procede a mostrar el formulario
                $_SESSION['callcenter']['estado_consola'] = 'logged-in';
                $respuesta['action'] = 'login';
                $bContinuar = FALSE;

            } elseif ($sEstado == 'logged-out') {
                // Reiniciar la sesión para poder modificar las variables
                session_start();

                // El procedimiento de login ha fallado, sin causa conocida
                $_SESSION['callcenter'] = generarEstadoInicial();
                $respuesta['action'] = 'error';
                $respuesta['message'] = _tr('Agent log-in terminated.');
                $bContinuar = FALSE;
            } elseif ($sEstado == 'error') {
                // Reiniciar la sesión para poder modificar las variables
                session_start();

                // Ocurre un error al consultar el estado del agente
                $_SESSION['callcenter'] = generarEstadoInicial();
                $respuesta['action'] = 'error';
                $respuesta['message'] = _tr('Agent log-in failed!').' - '.$oPaloConsola->errMsg;
                $bContinuar = FALSE;
            }
        }
    }

    if ($respuesta['action'] === 'login') {
        require_once '/var/www/html/modules/campaign_out/bin/campaign_agent_guard_trigger.php';
        campaignAgentGuardOnAgentLogin();
    }

// modified by Pajulio, Service Json AND return Replace by this code//
    header('Content-Type: application/json');
    echo json_encode($respuesta);
    $oPaloConsola->desconectarTodo();
    exit();
    
}

// Procedimiento para decidir qué acción tomar en el estado de sesión activa
function manejarSesionActiva($module_name, &$smarty, $sDirLocalPlantillas)
{
    $sContenido = '';
    $json_method = NULL;

    // Construir lista de todos los paneles conocidos
    $listpanels = array();
    foreach (scandir("modules/$module_name/panels/") as $panelname) {
        if ($panelname != '.' && $panelname != '..' && is_dir("modules/$module_name/panels/$panelname")) {
            $listpanels[] = $panelname;
        }
    }

    // Carga de todas las funciones auxiliares de los diálogos
    foreach ($listpanels as $panelname) {
        if (file_exists("modules/$module_name/panels/$panelname/index.php")) {
            if (file_exists("modules/$module_name/panels/$panelname/lang/en.lang"))
                load_language_module("$module_name/panels/$panelname");
            require_once "modules/$module_name/panels/$panelname/index.php";
        }
    }

    // Se verifica si el agente sigue logoneado en la cola de Asterisk
    $sAgente = $_SESSION['callcenter']['agente'];
    $sExtension = $_SESSION['callcenter']['extension'];
    $sAction = isset($_REQUEST['action']) ? $_REQUEST['action'] : '';
    $lightActions = array('savedisposition', 'getdispositions', 'refreshCallPanel');

    // Classificação de chamada: resposta rápida sem bloquear em ECCP/long-poll.
    if (in_array($sAction, $lightActions, true)) {
        if ($_SESSION['callcenter']['estado_consola'] != 'logged-in') {
            Header('Location: ?menu='.$module_name);
            return '';
        }
        $h = 'manejarSesionActiva_'.$sAction;
        return call_user_func($h, $module_name, $smarty, $sDirLocalPlantillas, null, null);
    }

    $oPaloConsola = new PaloSantoConsola($sAgente);
    $estado = $oPaloConsola->estadoAgenteLogoneado($sExtension);
    if ($estado['estadofinal'] != 'logged-in') {
        // Se marca el final de la sesión del agente en las tablas de auditoría
        $oPaloConsola->logoutAgente();
        $_SESSION['callcenter'] = generarEstadoInicial();

        // Para agente no logoneado, se redirecciona a la página de login
        Header('Location: ?menu='.$module_name);
        $sContenido = '';
    } else {
        $h = 'manejarSesionActiva_HTML';
        if (isset($_REQUEST['action'])) {
            $h = NULL;

            $regs = NULL;
            if (preg_match('/^(\w+)_(.*)$/', $_REQUEST['action'], $regs)) {
                $classname = 'Panel_'.ucfirst($regs[1]);
                $methodname = 'handleJSON_'.$regs[2];

                if (method_exists($classname, $methodname)) {
                    $h = array($classname, $methodname);
                }
            }
            if (is_null($h) && function_exists('manejarSesionActiva_'.$_REQUEST['action']))
                $h = 'manejarSesionActiva_'.$_REQUEST['action'];
            if (is_null($h))
                $h = 'manejarSesionActiva_unimplemented';
        }
        $sContenido = call_user_func($h, $module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado, $listpanels);
    }

    $oPaloConsola->desconectarTodo();

    return $sContenido;
}

function manejarSesionActiva_unimplemented($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode(array(
        'status'    =>  'error',
        'message'   =>  _tr('Unimplemented method'),
    ));

}

function _agent_console_normalizarLinkstart($linkstart)
{
    if (empty($linkstart)) {
        return '';
    }
    $timestamp = strtotime($linkstart);
    return $timestamp ? date('Y-m-d H:i:s', $timestamp) : (string)$linkstart;
}

/** Viabilidade Vivo — desativar globalmente alterando para FALSE. */
define('AGENT_CONSOLE_VIVO_VIABILIDADE_ATIVO', TRUE);

function _agent_console_vivoViabilidadeHabilitada($extension)
{
    if (!AGENT_CONSOLE_VIVO_VIABILIDADE_ATIVO) {
        return FALSE;
    }

    if (is_null($extension) || $extension === '') {
        return FALSE;
    }

    return preg_replace('/\D/', '', (string)$extension) !== '';
}

function _agent_console_aplicarCacheBustAssets($smarty, $module_name)
{
    $lista = $smarty->get_template_vars('LISTA_JQUERY_CSS');
    if (!is_array($lista)) {
        return;
    }

    $assets = array(
        "modules/$module_name/themes/default/js/javascript.js",
        "modules/$module_name/themes/default/js/vivovendas-viabilidade.js",
        "modules/$module_name/themes/default/css/issabel-callcenter.css",
    );

    foreach ($lista as &$item) {
        if (!is_array($item) || count($item) < 2 || empty($item[1])) {
            continue;
        }
        foreach ($assets as $assetPath) {
            if (strpos($item[1], $assetPath) === FALSE) {
                continue;
            }
            $fullPath = '/var/www/html/' . ltrim($assetPath, '/');
            if (!file_exists($fullPath)) {
                continue;
            }
            $version = filemtime($fullPath);
            if (strpos($item[1], '?') === FALSE) {
                $item[1] .= '?v=' . $version;
            }
        }
    }
    unset($item);

    $vivoJs = "modules/$module_name/themes/default/js/vivovendas-viabilidade.js";
    $vivoPath = '/var/www/html/' . ltrim($vivoJs, '/');
    $alreadyListed = false;
    foreach ($lista as $item) {
        if (is_array($item) && !empty($item[1]) && strpos($item[1], 'vivovendas-viabilidade.js') !== FALSE) {
            $alreadyListed = true;
            break;
        }
    }
    $sExtension = isset($_SESSION['callcenter']['extension'])
        ? $_SESSION['callcenter']['extension'] : '';
    if (_agent_console_vivoViabilidadeHabilitada($sExtension)
        && !$alreadyListed && file_exists($vivoPath)) {
        $lista[] = array('js', $vivoJs . '?v=' . filemtime($vivoPath));
    }

    $smarty->assign('LISTA_JQUERY_CSS', $lista);
}

function _agent_console_normalizarIdCampania($campaignId)
{
    if ($campaignId === '' || $campaignId === 'null') {
        return NULL;
    }
    return is_null($campaignId) ? NULL : (int)$campaignId;
}

function _agent_console_normalizarEstadoLlamadaCliente($estadoCliente)
{
    if (!is_array($estadoCliente)) {
        return array(
            'calltype'      => NULL,
            'campaign_id'   => NULL,
            'callid'        => NULL,
            'callnumber'    => NULL,
            'linkstart'     => NULL,
            'remote_channel'=> NULL,
            'uniqueid'      => NULL,
        );
    }

    foreach (array('calltype', 'callnumber', 'linkstart', 'remote_channel', 'uniqueid') as $k) {
        if (!isset($estadoCliente[$k]) || $estadoCliente[$k] === '' || $estadoCliente[$k] === 'null') {
            $estadoCliente[$k] = NULL;
        }
    }

    $estadoCliente['campaign_id'] = _agent_console_normalizarIdCampania(
        isset($estadoCliente['campaign_id']) ? $estadoCliente['campaign_id'] : NULL);

    if (!isset($estadoCliente['callid']) || $estadoCliente['callid'] === '' || $estadoCliente['callid'] === 'null') {
        $estadoCliente['callid'] = NULL;
    } elseif (!is_null($estadoCliente['callid'])) {
        $estadoCliente['callid'] = (int)$estadoCliente['callid'];
    }

    if (is_null($estadoCliente['calltype'])) {
        $estadoCliente['campaign_id'] = NULL;
        $estadoCliente['callid'] = NULL;
        $estadoCliente['callnumber'] = NULL;
        $estadoCliente['linkstart'] = NULL;
        $estadoCliente['remote_channel'] = NULL;
        $estadoCliente['uniqueid'] = NULL;
    } elseif (is_null($estadoCliente['callid'])
        && empty($estadoCliente['callnumber'])
        && empty($estadoCliente['linkstart'])
        && empty($estadoCliente['remote_channel'])
        && empty($estadoCliente['uniqueid'])) {
        $estadoCliente['campaign_id'] = NULL;
        $estadoCliente['calltype'] = NULL;
    }

    return $estadoCliente;
}

function _agent_console_esMismaLlamadaActiva($estadoCliente, $callinfo)
{
    if (!is_array($callinfo) || empty($callinfo['calltype'])) {
        return FALSE;
    }
    if (empty($estadoCliente['calltype'])) {
        return FALSE;
    }

    if ($estadoCliente['calltype'] != $callinfo['calltype']) {
        return FALSE;
    }

    $campaignCliente = _agent_console_normalizarIdCampania(
        isset($estadoCliente['campaign_id']) ? $estadoCliente['campaign_id'] : NULL);
    $campaignServidor = _agent_console_normalizarIdCampania(
        isset($callinfo['campaign_id']) ? $callinfo['campaign_id'] : NULL);
    if ($campaignCliente !== $campaignServidor) {
        return FALSE;
    }

    $callidCliente = isset($estadoCliente['callid']) ? (int)$estadoCliente['callid'] : 0;
    $callidServidor = isset($callinfo['callid']) ? (int)$callinfo['callid'] : 0;
    if ($callidServidor > 0) {
        return $callidCliente === $callidServidor;
    }

    $telefoneCliente = isset($estadoCliente['callnumber']) ? (string)$estadoCliente['callnumber'] : '';
    $telefoneServidor = isset($callinfo['callnumber']) ? (string)$callinfo['callnumber'] : '';
    if ($telefoneCliente !== $telefoneServidor) {
        return FALSE;
    }

    $linkCliente = _agent_console_normalizarLinkstart(
        isset($estadoCliente['linkstart']) ? $estadoCliente['linkstart'] : '');
    $linkServidor = _agent_console_normalizarLinkstart(
        isset($callinfo['linkstart']) ? $callinfo['linkstart'] : '');
    if ($linkCliente !== '' && $linkServidor !== '') {
        return $linkCliente === $linkServidor;
    }

    $chanCliente = isset($estadoCliente['remote_channel']) ? (string)$estadoCliente['remote_channel'] : '';
    $chanServidor = isset($callinfo['remote_channel']) ? (string)$callinfo['remote_channel'] : '';
    if ($chanCliente !== '' && $chanServidor !== '') {
        return $chanCliente === $chanServidor;
    }

    $uidCliente = isset($estadoCliente['uniqueid']) ? (string)$estadoCliente['uniqueid'] : '';
    $uidServidor = isset($callinfo['uniqueid']) ? (string)$callinfo['uniqueid'] : '';
    if ($uidCliente !== '' && $uidServidor !== '') {
        return $uidCliente === $uidServidor;
    }

    if ($linkCliente !== '' && $linkServidor === '') {
        return TRUE;
    }

    return FALSE;
}

function _agent_console_assegurarSecuenciaChamadaActiva($forcarNova = FALSE)
{
    if (!isset($_SESSION['callcenter']['call_seq_counter'])) {
        $_SESSION['callcenter']['call_seq_counter'] = 0;
    }
    if ($forcarNova || empty($_SESSION['callcenter']['active_call_seq'])) {
        $_SESSION['callcenter']['call_seq_counter']++;
        $_SESSION['callcenter']['active_call_seq'] = $_SESSION['callcenter']['call_seq_counter'];
    }
    return (int)$_SESSION['callcenter']['active_call_seq'];
}

function _agent_console_limparSecuenciaChamadaActiva()
{
    $_SESSION['callcenter']['active_call_seq'] = 0;
}

function _agent_console_clienteTemPainelSincronizado($estadoCliente)
{
    $clientSeq = isset($estadoCliente['call_seq']) ? (int)$estadoCliente['call_seq'] : 0;
    $panelLoaded = !empty($estadoCliente['panel_loaded']);
    $serverSeq = isset($_SESSION['callcenter']['active_call_seq'])
        ? (int)$_SESSION['callcenter']['active_call_seq'] : 0;

    return $serverSeq > 0 && $clientSeq === $serverSeq && $panelLoaded;
}

function _agent_console_callinfoDesdeEvento($evento)
{
    return array(
        'calltype'      =>  isset($evento['call_type']) ? $evento['call_type']
            : (isset($evento['calltype']) ? $evento['calltype'] : NULL),
        'campaign_id'   =>  isset($evento['campaign_id']) ? $evento['campaign_id'] : NULL,
        'callid'        =>  isset($evento['call_id']) ? $evento['call_id']
            : (isset($evento['callid']) ? $evento['callid'] : NULL),
        'callnumber'    =>  isset($evento['phone']) ? $evento['phone'] : NULL,
        'linkstart'     =>  isset($evento['datetime_linkstart']) ? $evento['datetime_linkstart']
            : (isset($evento['linkstart']) ? $evento['linkstart'] : NULL),
        'remote_channel'=>  isset($evento['remote_channel']) ? $evento['remote_channel'] : NULL,
        'uniqueid'      =>  isset($evento['uniqueid']) ? $evento['uniqueid'] : NULL,
    );
}

function _agent_console_enriquecerCallinfoDesdeEstado($callinfo, $estadoCliente)
{
    if (!is_array($callinfo)) {
        $callinfo = array();
    }
    if (!is_array($estadoCliente)) {
        return $callinfo;
    }

    $campos = array(
        'calltype', 'campaign_id', 'callid', 'callnumber',
        'linkstart', 'remote_channel', 'uniqueid', 'call_seq',
    );
    foreach ($campos as $campo) {
        $valor = isset($callinfo[$campo]) ? $callinfo[$campo] : NULL;
        if (($valor === NULL || $valor === '' || $valor === 0)
            && isset($estadoCliente[$campo])
            && $estadoCliente[$campo] !== NULL
            && $estadoCliente[$campo] !== '') {
            $callinfo[$campo] = $estadoCliente[$campo];
        }
    }

    return $callinfo;
}

function _agent_console_agregarEventoLlamada(&$respuestaEventos, $eventoLlamada)
{
    if (!isset($respuestaEventos['llamadas']) || !is_array($respuestaEventos['llamadas'])) {
        $respuestaEventos['llamadas'] = array();
    }
    $respuestaEventos['llamadas'][] = $eventoLlamada;
}

function _agent_console_ordenarEventosLlamada($eventos)
{
    $prioridad = array(
        'agentunlinked' => 0,
        'callprefetch'  => 1,
        'agentlinked'   => 2,
    );
    usort($eventos, function ($a, $b) use ($prioridad) {
        $pa = isset($prioridad[$a['event']]) ? $prioridad[$a['event']] : 99;
        $pb = isset($prioridad[$b['event']]) ? $prioridad[$b['event']] : 99;
        return $pa - $pb;
    });
    return $eventos;
}

function _agent_console_clientePrecisaPainelChamada($estadoCliente, $callinfo)
{
    if (!is_array($callinfo) || empty($callinfo['calltype'])) {
        return FALSE;
    }
    if (empty($estadoCliente['calltype'])) {
        return TRUE;
    }
    if (!_agent_console_esMismaLlamadaActiva($estadoCliente, $callinfo)) {
        return TRUE;
    }
    if (!_agent_console_clienteTemPainelSincronizado($estadoCliente)) {
        return TRUE;
    }
    return FALSE;
}

function _agent_console_construirPainelLlamadaActiva($smarty, $sDirLocalPlantillas,
    $oPaloConsola, $callinfo, $fallback = array())
{
    $infoLlamada = _agent_console_obtenerInfoLlamada(
        $oPaloConsola,
        $callinfo['calltype'],
        $callinfo['campaign_id'],
        $callinfo['callid'],
        !empty($fallback) ? $fallback : $callinfo);
    $infoCampania = _agent_console_resolverInfoCampania(
        $oPaloConsola,
        $callinfo['calltype'],
        $callinfo['campaign_id'],
        $infoLlamada);

    @session_start();
    $_SESSION['callcenter']['ultimo_calltype'] = $callinfo['calltype'];
    $_SESSION['callcenter']['ultimo_callid'] = $callinfo['callid'];
    $_SESSION['callcenter']['ultimo_callsurvey']['call_survey'] = isset($infoLlamada['call_survey'])
        ? $infoLlamada['call_survey'] : NULL;
    $_SESSION['callcenter']['ultimo_campaignform']['forms'] = $infoCampania['forms'];

    return construirRespuesta_agentlinked(
        $smarty, $sDirLocalPlantillas, $oPaloConsola, $callinfo, $infoLlamada, $infoCampania);
}

function _agent_console_normalizarFallbackInfoLlamada($fallback, $calltype, $campaign_id, $callid)
{
    if (!is_array($fallback)) {
        $fallback = array();
    }

    $info = array();
    foreach (array('phone' => array('phone', 'callnumber'), 'queue' => array('queue', 'queuenumber')) as $target => $sources) {
        foreach ($sources as $src) {
            if (!empty($fallback[$src])) {
                $info[$target] = $fallback[$src];
                break;
            }
        }
    }
    if (!empty($fallback['call_attributes']) && is_array($fallback['call_attributes'])) {
        $info['call_attributes'] = $fallback['call_attributes'];
    }
    if (!empty($fallback['matching_contacts']) && is_array($fallback['matching_contacts'])) {
        $info['matching_contacts'] = $fallback['matching_contacts'];
    }
    if (isset($fallback['call_survey'])) {
        $info['call_survey'] = $fallback['call_survey'];
    }

    $info['calltype'] = !empty($calltype)
        ? $calltype
        : (isset($fallback['calltype']) ? $fallback['calltype'] : (isset($fallback['call_type']) ? $fallback['call_type'] : NULL));
    $info['campaign_id'] = !is_null($campaign_id)
        ? $campaign_id
        : (isset($fallback['campaign_id']) ? $fallback['campaign_id'] : NULL);
    $info['call_id'] = !empty($callid)
        ? $callid
        : (isset($fallback['call_id']) ? $fallback['call_id'] : (isset($fallback['callid']) ? $fallback['callid'] : NULL));

    return $info;
}

function _agent_console_getCallCenterDb()
{
    static $pDB = null;
    if (!is_null($pDB)) {
        return $pDB;
    }

    global $arrConfModule;
    $sDsn = (is_array($arrConfModule) && !empty($arrConfModule['cadena_dsn']))
        ? $arrConfModule['cadena_dsn']
        : 'mysql://asterisk:asterisk@localhost/call_center';
    $pDB = new paloDB($sDsn);
    if (!is_object($pDB) || $pDB->errMsg != '') {
        return NULL;
    }

    return $pDB;
}

function _agent_console_leerAtributosLlamadaDB($calltype, $callid)
{
    if ($calltype !== 'outgoing' || empty($callid)) {
        return array();
    }

    $pDB = _agent_console_getCallCenterDb();
    if (is_null($pDB)) {
        return array();
    }

    $attrs = $pDB->fetchTable(
        'SELECT columna, value, column_number FROM call_attribute '.
        'WHERE id_call = ? ORDER BY column_number ASC',
        TRUE,
        array((int)$callid)
    );
    if (!is_array($attrs) || count($attrs) <= 0) {
        return array();
    }

    $out = array();
    foreach ($attrs as $a) {
        $iOrden = isset($a['column_number']) ? (int)$a['column_number'] : count($out);
        $sLabel = isset($a['columna']) ? trim((string)$a['columna']) : '';
        if ($sLabel === '') {
            $sLabel = _tr('Field').' '.$iOrden;
        }
        $out[$iOrden] = array(
            'label' =>  $sLabel,
            'value' =>  isset($a['value']) ? (string)$a['value'] : '',
        );
    }
    ksort($out);

    return $out;
}

function _agent_console_leerTelefonoLlamadaDB($calltype, $campaign_id, $callid)
{
    if ($calltype !== 'outgoing' || empty($callid) || empty($campaign_id)) {
        return '';
    }

    $pDB = _agent_console_getCallCenterDb();
    if (is_null($pDB)) {
        return '';
    }

    $rows = $pDB->fetchTable(
        'SELECT phone FROM calls WHERE id_campaign = ? AND id = ? LIMIT 1',
        TRUE,
        array((int)$campaign_id, (int)$callid)
    );
    if (!is_array($rows) || count($rows) <= 0 || empty($rows[0]['phone'])) {
        return '';
    }

    return (string)$rows[0]['phone'];
}

function _agent_console_enriquecerInfoLlamadaDesdeDb($infoLlamada, $calltype, $campaign_id, $callid)
{
    if (!is_array($infoLlamada)) {
        $infoLlamada = array();
    }
    if (_agent_console_infoLlamadaSinDatosCliente($infoLlamada)
        && $calltype === 'outgoing' && !empty($callid)) {
        $dbAttrs = _agent_console_leerAtributosLlamadaDB($calltype, $callid);
        if (!empty($dbAttrs)) {
            $infoLlamada['call_attributes'] = $dbAttrs;
        }
        if (empty($infoLlamada['phone'])) {
            $sPhone = _agent_console_leerTelefonoLlamadaDB($calltype, $campaign_id, $callid);
            if ($sPhone !== '') {
                $infoLlamada['phone'] = $sPhone;
            }
        }
    }

    return $infoLlamada;
}

function _agent_console_infoLlamadaSinDatosCliente($infoLlamada)
{
    if (!is_array($infoLlamada) || count($infoLlamada) == 0) {
        return TRUE;
    }
    if (!empty($infoLlamada['call_attributes'])) {
        return FALSE;
    }
    if (!empty($infoLlamada['matching_contacts'])) {
        return FALSE;
    }
    return empty($infoLlamada['phone']);
}

function _agent_console_fusionarInfoLlamadaConFallback($infoLlamada, $fallbackInfo)
{
    if (!is_array($infoLlamada)) {
        return $fallbackInfo;
    }
    foreach (array('phone', 'queue', 'call_survey') as $k) {
        if (empty($infoLlamada[$k]) && !empty($fallbackInfo[$k])) {
            $infoLlamada[$k] = $fallbackInfo[$k];
        }
    }
    if (empty($infoLlamada['call_attributes']) && !empty($fallbackInfo['call_attributes'])) {
        $infoLlamada['call_attributes'] = $fallbackInfo['call_attributes'];
    }
    if (empty($infoLlamada['matching_contacts']) && !empty($fallbackInfo['matching_contacts'])) {
        $infoLlamada['matching_contacts'] = $fallbackInfo['matching_contacts'];
    }
    if (empty($infoLlamada['calltype']) && !empty($fallbackInfo['calltype'])) {
        $infoLlamada['calltype'] = $fallbackInfo['calltype'];
    }
    if (!isset($infoLlamada['campaign_id']) && isset($fallbackInfo['campaign_id'])) {
        $infoLlamada['campaign_id'] = $fallbackInfo['campaign_id'];
    }
    if (empty($infoLlamada['call_id']) && !empty($fallbackInfo['call_id'])) {
        $infoLlamada['call_id'] = $fallbackInfo['call_id'];
    }
    return $infoLlamada;
}

function _agent_console_resolverInfoCampania($oPaloConsola, $calltype, $campaign_id, $infoLlamada)
{
    if ($calltype == 'incoming' && is_null($campaign_id)) {
        $infoCampania = array('forms' => NULL);
        if (is_array($infoLlamada) && !empty($infoLlamada['queue'])) {
            $infoCampania['queue'] = $infoLlamada['queue'];
            $infoCampania['script'] = $oPaloConsola->leerScriptCola($infoLlamada['queue']);
        }
        return $infoCampania;
    }

    return $oPaloConsola->leerInfoCampania($calltype, $campaign_id);
}

function _agent_console_obtenerInfoLlamada($oPaloConsola, $calltype, $campaign_id, $callid, $fallback = array())
{
    $fallbackInfo = _agent_console_normalizarFallbackInfoLlamada($fallback, $calltype, $campaign_id, $callid);
    $infoLlamada = $oPaloConsola->leerInfoLlamada($calltype, $campaign_id, $callid);

    if (!is_array($infoLlamada) || count($infoLlamada) == 0 || _agent_console_infoLlamadaSinDatosCliente($infoLlamada)) {
        if (is_array($infoLlamada) && count($infoLlamada) > 0) {
            $infoLlamada = _agent_console_fusionarInfoLlamadaConFallback($infoLlamada, $fallbackInfo);
        } else {
            $infoLlamada = $fallbackInfo;
        }

        // getcallinfo pode ainda não estar pronto logo após agentlinked — tentar uma vez.
        if (_agent_console_infoLlamadaSinDatosCliente($infoLlamada)
            && ($callid !== NULL && $callid !== '' || !empty($fallbackInfo['phone']))) {
            for ($tentativa = 0; $tentativa < 6; $tentativa++) {
                usleep(400000);
                $retry = $oPaloConsola->leerInfoLlamada($calltype, $campaign_id, $callid);
                if (is_array($retry) && !_agent_console_infoLlamadaSinDatosCliente($retry)) {
                    $infoLlamada = _agent_console_fusionarInfoLlamadaConFallback($retry, $fallbackInfo);
                    break;
                }
            }
        }
    } else {
        $infoLlamada = _agent_console_fusionarInfoLlamadaConFallback($infoLlamada, $fallbackInfo);
    }

    $infoLlamada = _agent_console_enriquecerInfoLlamadaDesdeDb(
        $infoLlamada, $calltype, $campaign_id, $callid);

    if (!isset($infoLlamada['call_attributes']) || !is_array($infoLlamada['call_attributes'])) {
        $infoLlamada['call_attributes'] = array();
    }
    if (!isset($infoLlamada['matching_contacts']) || !is_array($infoLlamada['matching_contacts'])) {
        $infoLlamada['matching_contacts'] = array();
    }
    if (empty($infoLlamada['phone']) && !empty($fallbackInfo['phone'])) {
        $infoLlamada['phone'] = $fallbackInfo['phone'];
    }
    if (empty($infoLlamada['calltype']) && !empty($calltype)) {
        $infoLlamada['calltype'] = $calltype;
    }

    return $infoLlamada;
}

function _agent_console_normalizarTextoCampoViabilidade($s)
{
    $s = trim((string)$s);
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if ($converted !== FALSE) {
            $s = $converted;
        }
    }
    return strtolower($s);
}

function _agent_console_labelEhCepViabilidade($label)
{
    $n = _agent_console_normalizarTextoCampoViabilidade($label);
    return (strpos($n, 'cep') !== FALSE || strpos($n, 'codigo postal') !== FALSE);
}

function _agent_console_labelEhNumeroViabilidade($label)
{
    $n = _agent_console_normalizarTextoCampoViabilidade($label);
    if (strpos($n, 'numero') !== FALSE || strpos($n, 'nro') !== FALSE) {
        return TRUE;
    }
    if (strpos($n, 'num imovel') !== FALSE || strpos($n, 'numero imovel') !== FALSE) {
        return TRUE;
    }
    return in_array($n, array('num', 'n', 'no', 'nº'));
}

function _agent_console_labelEhLocalizacaoViabilidade($label)
{
    $n = _agent_console_normalizarTextoCampoViabilidade($label);
    return (
        strpos($n, 'localizacao') !== FALSE ||
        strpos($n, 'endereco') !== FALSE ||
        strpos($n, 'logradouro') !== FALSE
    );
}

function _agent_console_normalizarCepViabilidade($value)
{
    return substr(preg_replace('/\D/', '', (string)$value), 0, 8);
}

function _agent_console_extrairNumeroDeTextoViabilidade($text)
{
    $text = trim((string)$text);
    if ($text === '') {
        return '';
    }
    if (preg_match('/(?:n[º°o\.]?\s*|numero\s*|,\s*)(\d+[a-zA-Z]?)(?:\s*[,;\-]|$)/iu', $text, $m)) {
        return $m[1];
    }
    if (preg_match_all('/\b(\d{1,5}[a-zA-Z]?)\b/', $text, $matches) && !empty($matches[1])) {
        return (string)end($matches[1]);
    }
    return '';
}

function _agent_console_extrairEnderecoViabilidade($infoLlamada)
{
    $cep = '';
    $numero = '';
    $localizacao = '';

    if (!empty($infoLlamada['call_attributes']) && is_array($infoLlamada['call_attributes'])) {
        foreach ($infoLlamada['call_attributes'] as $attr) {
            $label = isset($attr['label']) ? $attr['label'] : '';
            $value = isset($attr['value']) ? trim((string)$attr['value']) : '';
            if ($value === '') {
                continue;
            }

            if ($cep === '' && _agent_console_labelEhCepViabilidade($label)) {
                $cep = _agent_console_normalizarCepViabilidade($value);
            }
            if ($numero === '' && _agent_console_labelEhNumeroViabilidade($label)) {
                $numero = preg_replace('/[^\dA-Za-z\-\/]/', '', $value);
            }
            if ($localizacao === '' && _agent_console_labelEhLocalizacaoViabilidade($label)) {
                $localizacao = $value;
            }
        }
    }

    if ($cep === '' && $localizacao !== '' && preg_match('/\b(\d{5})-?(\d{3})\b/', $localizacao, $m)) {
        $cep = $m[1].$m[2];
    }

    if ($numero === '' && $localizacao !== '') {
        $numero = _agent_console_extrairNumeroDeTextoViabilidade($localizacao);
    }

    return array(
        'cep'       =>  $cep,
        'numero'    =>  $numero,
    );
}

function construirRespuesta_callprefetch($smarty, $sDirLocalPlantillas, $oPaloConsola,
    $calltype, $campaign_id, $callid, $phone)
{
    $infoLlamada = _agent_console_obtenerInfoLlamada(
        $oPaloConsola, $calltype, $campaign_id, $callid,
        array('phone' => $phone, 'calltype' => $calltype, 'call_type' => $calltype, 'call_id' => $callid));
    $infoCampania = _agent_console_resolverInfoCampania($oPaloConsola, $calltype, $campaign_id, $infoLlamada);
    if (!is_array($infoCampania)) {
        $infoCampania = array('forms' => NULL, 'script' => _tr('(No script available)'));
    }
    if (empty($infoCampania['script'])) {
        $infoCampania['script'] = _tr('(No script available)');
    }

    $sNombreCliente = isset($infoLlamada['call_attributes'][1])
        ? $infoLlamada['call_attributes'][1]['value']
        : _tr('(unavailable)');

    @session_start();
    $callSeq = isset($_SESSION['callcenter']['active_call_seq'])
        ? (int)$_SESSION['callcenter']['active_call_seq'] : 0;
    $vivoEndereco = _agent_console_extrairEnderecoViabilidade($infoLlamada);

    return array(
        'event'                 =>  'callprefetch',
        'calltype'              =>  $calltype,
        'campaign_id'           =>  $campaign_id,
        'callid'                =>  $callid,
        'callnumber'            =>  $infoLlamada['phone'],
        'call_seq'              =>  $callSeq,
        'txt_contacto_telefono' =>  $infoLlamada['phone'],
        'txt_contacto_nombres'  =>  $sNombreCliente,
        'vivo_cep'              =>  $vivoEndereco['cep'],
        'vivo_numero'           =>  $vivoEndereco['numero'],
        'llamada_informacion'   =>  _manejarSesionActiva_HTML_generarInformacion(
            $smarty, $sDirLocalPlantillas, $infoLlamada, $infoCampania),
        'llamada_formulario'    =>  _manejarSesionActiva_HTML_generarFormulario(
            $smarty, $sDirLocalPlantillas, $infoLlamada, $infoCampania),
        'llamada_script'        =>  $infoCampania['script'],
    );
}

function manejarSesionActiva_HTML($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado, $listpanels)
{
    $oPaloConsola->escucharProgresoLlamada(TRUE);
    _agent_console_aplicarCacheBustAssets($smarty, $module_name);

    // Incluir bibliotecas javascript de paneles
    $listaLibsJS_modulo = explode("\n", $smarty->get_template_vars('HEADER_MODULES'));
    foreach ($listpanels as $panelname) {
        foreach (scandir("modules/$module_name/panels/$panelname/js") as $jslib) {
            if ($jslib != '.' && $jslib != '..') {
                array_push($listaLibsJS_modulo, "<script type='text/javascript' src='modules/$module_name/panels/$panelname/js/$jslib'></script>");
            }
        }
    }
    $smarty->assign('HEADER_MODULES', implode("\n", $listaLibsJS_modulo));

    $bInactivarBotonColgar = FALSE;
    $bPuedeConfirmarContacto = FALSE;

    // Acciones para mostrar la pantalla principal, fuera de cualquier acción AJAX
    for ($i = 0; $i < 24; $i++) { $ii = sprintf('%02d', $i); $comboHora[$ii] = $ii; }
    for ($i = 0; $i < 60; $i++) { $ii = sprintf('%02d', $i); $comboMinuto[$ii] = $ii; }
    $smarty->assign(array(
        'FRAMEWORK_TIENE_TITULO_MODULO' => existeSoporteTituloFramework(),
        'icon'                          => 'modules/'.$module_name.'/images/call_center.png',
        'title'                         =>  _tr('Agent Console').': '.$_SESSION['callcenter']['agente_nombre'],
        'BTN_COLGAR_LLAMADA'            =>  _tr('Hangup'),
        'BTN_TRANSFER'                  =>  _tr('Transfer'),
        'BTN_VTIGERCRM'                 =>  file_exists('/var/www/html/vtigercrm') ? _tr('VTiger CRM') : NULL,
        'BTN_FINALIZAR_LOGIN'           =>  _tr('End session'),
        'TITLE_BREAK_DIALOG'            =>  _tr('Select break type'),
        'LBL_CONTACTO_TELEFONO'         =>  _tr('Phone number'),
        'LBL_CONTACTO_NOMBRES'          =>  _tr('Names'),
        'TEXTO_CONTACTO_NOMBRES'        =>  '',
        'TEXTO_CONTACTO_TELEFONO'       =>  '',
        'BTN_AGENDAR_LLAMADA'           =>  _tr('Schedule call'),
        'TITLE_TRANSFER_DIALOG'         =>  _tr('Select extension to transfer to'),
        'LBL_TRANSFER_BLIND'            =>  _tr('Blind transfer'),
        'LBL_TRANSFER_ATTENDED'         =>  _tr('Attended transfer'),
        'TITLE_SCHEDULE_CALL'           =>  _tr('Schedule call'),
        'LBL_SCHEDULE_CAMPAIGN_END'     =>  _tr('Call at end of campaign'),
        'LBL_SCHEDULE_BYDATE'           =>  _tr('Schedule at date'),
        'LBL_SCHEDULE_DATE_START'       =>  _tr('Start date'),
        'LBL_SCHEDULE_DATE_END'         =>  _tr('End date'),
        'LBL_SCHEDULE_TIME_START'       =>  _tr('Start time'),
        'LBL_SCHEDULE_TIME_END'         =>  _tr('End time'),
        'LBL_SCHEDULE_SAME_AGENT'       =>  _tr('Schedule to same agent'),
        'SCHEDULE_TIME_HH'              =>  $comboHora,
        'SCHEDULE_TIME_MM'              =>  $comboMinuto,
        'TAB_LLAMADA'                   =>  _tr('Call'),
        'TAB_LLAMADA_INFO'              =>  _tr('Information'),
        'TAB_LLAMADA_SCRIPT'            =>  _tr('Script'),
        'TAB_LLAMADA_FORM'              =>  _tr('Forms'),
        'CRONOMETRO'                    =>  '00:00:00',
        'LISTA_BREAKS'                  =>  $oPaloConsola->listarBreaks(),
        'CONTENIDO_LLAMADA_INFORMACION' =>  '',
        'CONTENIDO_LLAMADA_SCRIPT'      =>  '',
        'CONTENIDO_LLAMADA_FORMULARIO'  =>  '',
        'CALLINFO_CALLTYPE'             =>  '',
        'BTN_HOLD'                      =>  $estado['onhold'] ? _tr('End Hold') : _tr('Hold'),
        'BTN_GUARDAR_FORMULARIOS'       =>  _tr('Save data'),
        'BTN_VIVO_ENCERRAR_SESSAO'      =>  'Encerrar sessão Vivo',
        'LBL_SEARCH_CONTACT'            =>  _tr('Search contact'),
        'LBL_SEARCH_CONTACT_PLACEHOLDER'=>  _tr('Phone number...'),
        'BTN_SEARCH_CONTACT'            =>  _tr('Search'),
        'TITLE_CONTACT_LOOKUP'          =>  _tr('Campaign contact'),
        'BTN_CLOSE_CONTACT_LOOKUP'      =>  _tr('Close'),
        'TITLE_CALL_DISPOSITION'        =>  _tr('Call disposition'),
        'LBL_CALL_DISPOSITION'          =>  _tr('Disposition'),
        'LBL_CALL_DISPOSITION_NOTE'     =>  _tr('Notes'),
        'LBL_CALL_DISPOSITION_HINT'     =>  _tr('Please classify the contact before continuing'),
        'BTN_SAVE_DISPOSITION'          =>  _tr('Save disposition'),
    ));
    require_once "modules/$module_name/libs/paloSantoCampaignContactSearch.class.php";
    $searchCampaignIds = agent_console_resolverCampanhasBusca($oPaloConsola, $estado, NULL);
    $estadoInicial = array(
        'onhold'            =>  $estado['onhold'],
        'break_id'          =>  is_null($estado['pauseinfo']) ? NULL : $estado['pauseinfo']['pauseid'],
        'calltype'          =>  NULL,
        'campaign_id'       =>  NULL,
        'callid'            =>  NULL,
        'timer_seconds'     =>  '',
        'url'               =>  NULL,
        'urldescription'    =>  NULL,
        'urlopentype'       =>  NULL,
        'url2'              =>  NULL,
        'urldescription2'   =>  NULL,
        'urlopentype2'      =>  NULL,
        'url3'              =>  NULL,
        'urldescription3'   =>  NULL,
        'urlopentype3'      =>  NULL,
        'waitingcall'       =>  FALSE,
        'search_campaign_ids' => $searchCampaignIds,
        'agent_extension'   =>  isset($_SESSION['callcenter']['extension'])
            ? (string)$_SESSION['callcenter']['extension'] : '',
        'vivo_viabilidade_enabled' =>  _agent_console_vivoViabilidadeHabilitada(
            isset($_SESSION['callcenter']['extension']) ? $_SESSION['callcenter']['extension'] : ''),
    );

    $smarty->assign('VIVO_VIABILIDADE_ENABLED', $estadoInicial['vivo_viabilidade_enabled']);

    // Decidir estado del break a mostrar
    if (!is_null($estado['pauseinfo'])) {
        $_SESSION['callcenter']['break_iniciado'] = $estado['pauseinfo']['pausestart'];
        $iDuracionPausaActual = time() - strtotime($estado['pauseinfo']['pausestart']);
        $iDuracionPausa = $iDuracionPausaActual + $_SESSION['callcenter']['break_acumulado'];
        $smarty->assign(array(
            'CLASS_BOTON_BREAK'             =>  'issabel-callcenter-boton-unbreak',
            'CLASS_ESTADO_AGENTE_INICIAL'   =>  'issabel-callcenter-class-estado-break',
            'BTN_BREAK'                     =>  _tr('End Break'),
            'TEXTO_ESTADO_AGENTE_INICIAL'   =>  _tr('On break').': '.$estado['pauseinfo']['pausename'],

            // TODO: debe contener tiempo acumulado de break desde inicio sesión
            // TODO: idea: sumar inicios y finales de breaks en variable sesión
            'CRONOMETRO'                    =>  sprintf('%02d:%02d:%02d',
                ($iDuracionPausa - ($iDuracionPausa % 3600)) / 3600,
                (($iDuracionPausa - ($iDuracionPausa % 60)) / 60) % 60,
                $iDuracionPausa % 60),
        ));
        $estadoInicial['timer_seconds'] = $iDuracionPausa;
    } else {
        if (!is_null($_SESSION['callcenter']['break_iniciado'])) {
        	/* Si esta condición se cumple, entonces se ha perdido el evento
             * pauseexit durante la espera en manejarSesionActiva_checkStatus().
             * Se hace la suposición de que el refresco ocurre poco después de
             * que termina el break, y que por lo tanto el error al usar time()
             * como fin del break es pequeño.
             */
            $_SESSION['callcenter']['break_acumulado'] += time() - strtotime($_SESSION['callcenter']['break_iniciado']);
        }

        $smarty->assign(array(
            'CLASS_BOTON_BREAK'             =>  'issabel-callcenter-boton-break',
            'BTN_BREAK'                     =>  _tr('Take Break'),
            'CLASS_ESTADO_AGENTE_INICIAL'   =>  'issabel-callcenter-class-estado-ocioso',
            'TEXTO_ESTADO_AGENTE_INICIAL'   =>  _tr('No active call'),
        ));
        $_SESSION['callcenter']['break_iniciado'] = NULL;
    }

    // Cambios según agente conectado a una llamada versus ocioso
    if (!is_null($estado['callinfo'])) {
        // Información sobre la llamada conectada
        $infoLlamada = _agent_console_obtenerInfoLlamada(
            $oPaloConsola,
            $estado['callinfo']['calltype'],
            $estado['callinfo']['campaign_id'],
            $estado['callinfo']['callid'],
            $estado['callinfo']);
        $infoCampania = _agent_console_resolverInfoCampania(
            $oPaloConsola,
            $estado['callinfo']['calltype'],
            $estado['callinfo']['campaign_id'],
            $infoLlamada);
        if (is_null($infoCampania['script']) || $infoCampania['script'] == '')
            $infoCampania['script'] = _tr('(No script available)');

        // Variables de canal de la llamada activa
        $chanvars = $oPaloConsola->leerVariablesCanalLlamadaActiva();

        // Almacenar para regenerar formulario
        $_SESSION['callcenter']['ultimo_calltype'] = $estado['callinfo']['calltype'];
        $_SESSION['callcenter']['ultimo_callid'] = $estado['callinfo']['callid'];
        $_SESSION['callcenter']['ultimo_callsurvey']['call_survey'] = $infoLlamada['call_survey'];
        $_SESSION['callcenter']['ultimo_campaignform']['forms'] = $infoCampania['forms'];

        // Fecha completa de la llamada
        $iDuracionLlamada = time() - strtotime($estado['callinfo']['linkstart']);

        // Asignaciones independientes del tipo de llamada
        $bInactivarBotonColgar = false; // Se usa para botón hangup y botón transfer
        $smarty->assign(array(
            'CLASS_ESTADO_AGENTE_INICIAL'   =>  'issabel-callcenter-class-estado-activo',
            'TEXTO_ESTADO_AGENTE_INICIAL'   =>  _tr('Connected to call'),
            'CALLINFO_CALLTYPE'             =>  $estado['callinfo']['calltype'],

            // TODO: debe contener tiempo transcurrido en llamada
            'CRONOMETRO'                    =>  sprintf('%02d:%02d:%02d',
                ($iDuracionLlamada - ($iDuracionLlamada % 3600)) / 3600,
                (($iDuracionLlamada - ($iDuracionLlamada % 60)) / 60) % 60,
                $iDuracionLlamada % 60),

            'CONTENIDO_LLAMADA_INFORMACION' =>  _manejarSesionActiva_HTML_generarInformacion($smarty, $sDirLocalPlantillas, $infoLlamada, $infoCampania),
            'CONTENIDO_LLAMADA_FORMULARIO'  =>  _manejarSesionActiva_HTML_generarFormulario($smarty, $sDirLocalPlantillas, $infoLlamada, $infoCampania),
            'CONTENIDO_LLAMADA_SCRIPT'      =>  $infoCampania['script'],
        ));
        $estadoInicial['timer_seconds'] = $iDuracionLlamada;
        $estadoInicial['calltype'] = $estado['callinfo']['calltype'];
        $estadoInicial['campaign_id'] = $estado['callinfo']['campaign_id'];
        $estadoInicial['callid'] = $estado['callinfo']['callid'];
        $estadoInicial['callnumber'] = $estado['callinfo']['callnumber'];
        $estadoInicial['linkstart'] = $estado['callinfo']['linkstart'];
        $estadoInicial['remote_channel'] = isset($estado['callinfo']['remote_channel'])
            ? $estado['callinfo']['remote_channel'] : NULL;
        $estadoInicial['uniqueid'] = isset($estado['callinfo']['uniqueid'])
            ? $estado['callinfo']['uniqueid'] : NULL;
        @session_start();
        if (empty($_SESSION['callcenter']['active_call_seq'])) {
            _agent_console_assegurarSecuenciaChamadaActiva(FALSE);
        }
        $estadoInicial['call_seq'] = (int)$_SESSION['callcenter']['active_call_seq'];
        $estadoInicial['panel_loaded'] = TRUE;

        $estadoInicial['urlopentype'] = isset($infoCampania['urlopentype']) ? $infoCampania['urlopentype'] : NULL;
        $estadoInicial['urldescription'] = isset($infoCampania['urldescription']) ? $infoCampania['urldescription'] : NULL;
        $estadoInicial['url'] = is_null($estadoInicial['urlopentype'])
            ? NULL : construirUrlExterno($infoCampania['urltemplate'], $infoLlamada + array(
                'callnumber'        =>  $estado['callinfo']['callnumber'],
                'callid'            =>  $infoLlamada['call_id'],
                'agent_number'      =>  $estado['callinfo']['agent_number'],
                'remote_channel'    =>  $estado['callinfo']['remote_channel']),
                $chanvars);

        // Para url2, urldescription2 y urlopentype2
        $estadoInicial['urlopentype2'] = isset($infoCampania['urlopentype2']) ? $infoCampania['urlopentype2'] : NULL;
        $estadoInicial['urldescription2'] = isset($infoCampania['urldescription2']) ? $infoCampania['urldescription2'] : NULL;
        $estadoInicial['url2'] = is_null($estadoInicial['urlopentype2'])
            ? NULL : construirUrlExterno($infoCampania['urltemplate2'], $infoLlamada + array(
                'callnumber'        =>  $estado['callinfo']['callnumber'],
                'callid'            =>  $infoLlamada['call_id'],
                'agent_number'      =>  $estado['callinfo']['agent_number'],
                'remote_channel'    =>  $estado['callinfo']['remote_channel']),
                $chanvars);

        // Para url3, urldescription3 y urlopentype3
        $estadoInicial['urlopentype3'] = isset($infoCampania['urlopentype3']) ? $infoCampania['urlopentype3'] : NULL;
        $estadoInicial['urldescription3'] = isset($infoCampania['urldescription3']) ? $infoCampania['urldescription3'] : NULL;
        $estadoInicial['url3'] = is_null($estadoInicial['urlopentype3'])
            ? NULL : construirUrlExterno($infoCampania['urltemplate3'], $infoLlamada + array(
                'callnumber'        =>  $estado['callinfo']['callnumber'],
                'callid'            =>  $infoLlamada['call_id'],
                'agent_number'      =>  $estado['callinfo']['agent_number'],
                'remote_channel'    =>  $estado['callinfo']['remote_channel']),
                $chanvars);
    } elseif (!is_null($estado['waitedcallinfo'])) {
        $estadoInicial['waitingcall'] = TRUE;


        $smarty->assign(array(
            'CLASS_ESTADO_AGENTE_INICIAL'   =>  'issabel-callcenter-class-estado-esperando',
            'TEXTO_ESTADO_AGENTE_INICIAL'   =>  _tr('Waiting for call'),
            'CONTENIDO_LLAMADA_FORMULARIO'  =>  is_null($_SESSION['callcenter']['ultimo_calltype'])
                ? ''
                : _manejarSesionActiva_HTML_generarFormulario($smarty, $sDirLocalPlantillas,
                        $_SESSION['callcenter']['ultimo_callsurvey'],
                        $_SESSION['callcenter']['ultimo_campaignform']),
        ));
    } else {
    	$bInactivarBotonColgar = true; // Se usa para botón hangup y botón transfer
        $smarty->assign(array(
            'CONTENIDO_LLAMADA_FORMULARIO'  =>  is_null($_SESSION['callcenter']['ultimo_calltype'])
                ? ''
                : _manejarSesionActiva_HTML_generarFormulario($smarty, $sDirLocalPlantillas,
                        $_SESSION['callcenter']['ultimo_callsurvey'],
                        $_SESSION['callcenter']['ultimo_campaignform']),
        ));
    }
    $json = new Services_JSON();
    $smarty->assign(array(
        'APPLY_UI_STYLES'   =>  $json->encode(array(
            'break_commit'              =>  _tr('Take Break'),
            'break_dismiss'             =>  _tr('Dismiss'),
            'transfer_commit'           =>  _tr('Transfer'),
            'transfer_dismiss'          =>  _tr('Dismiss'),
            'schedule_commit'           =>  _tr('Schedule'),
            'schedule_dismiss'          =>  _tr('Dismiss'),
            'disposition_commit'        =>  _tr('Save disposition'),
            'disposition_dismiss'       =>  _tr('Dismiss'),
            'external_url_tab'          =>  _tr('External site'),
            'schedule_call_error_msg_missing_date' => _tr('Start and end date are required for date scheduling.'),
            'no_call'                   =>  $bInactivarBotonColgar,
            'can_confirm_contact'       =>  (isset($infoLlamada['matching_contacts']) && (count($infoLlamada['matching_contacts']) > 1)),
            'can_save_formdata'         =>  !is_null($_SESSION['callcenter']['ultimo_calltype']),
            'vivo_viabilidade_enabled'  =>  $estadoInicial['vivo_viabilidade_enabled'],
            'contact_search'            =>  array(
                'min_digits'        =>  _tr('Enter at least 4 digits to search'),
                'searching'         =>  _tr('Searching contact...'),
                'close'             =>  _tr('Close'),
                'phone'             =>  _tr('Phone number'),
                'campaign'          =>  _tr('Campaign'),
                'status'            =>  _tr('Status'),
                'retries'           =>  _tr('Retries'),
                'dnc'               =>  _tr('Do not call'),
                'agent'             =>  _tr('Agent'),
                'last_call'         =>  _tr('Last call'),
                'duration'          =>  _tr('Duration'),
                'attributes'        =>  _tr('Contact data'),
                'forms'             =>  _tr('Forms'),
                'yes'               =>  _tr('Yes'),
                'no'                =>  _tr('No'),
                'results'           =>  _tr('Results found'),
            ),
            )),
        'INITIAL_CLIENT_STATE'  =>  $json->encode($estadoInicial),
    ));

    // Se invoca la preparación de las plantillas de cada panel
    $tpath = explode('/', $sDirLocalPlantillas);
    array_pop($tpath); array_pop($tpath);
    $tpath = implode('/', $tpath).'/panels';
    $htmlpanels = array();
    foreach ($listpanels as $panelname) {
        // No hay soporte de namespace en PHP 5.1, se simula con una clase
        $classname = 'Panel_'.ucfirst($panelname);
        if (class_exists($classname) && method_exists($classname, 'templateContent')) {
            $tc = call_user_func(array($classname, 'templateContent'), $module_name,
                $smarty, $tpath.'/'.$panelname.'/tpl', $oPaloConsola, $estado);
            $tc['panelname'] = $panelname;
            $htmlpanels[] = $tc;
        }
    }
    $smarty->assign('CUSTOM_PANELS', $htmlpanels);
    $webphoneConfig = isset($_SESSION['callcenter']['webphone']) ? $_SESSION['callcenter']['webphone'] : array();
    if (count($webphoneConfig) == 0 && isset($_SESSION['callcenter']['extension'])) {
        $webphoneConfig = _construirConfiguracionWebphone($_SESSION['callcenter']['extension']);
        $_SESSION['callcenter']['webphone'] = $webphoneConfig;
    }
    $smarty->assign('WEBPHONE_AVAILABLE', (count($webphoneConfig) > 0));
    $smarty->assign('WEBPHONE_IFRAME_URL', '/modules/agent_console/webphone/index.html');

    return $smarty->fetch("$sDirLocalPlantillas/agent_console.tpl");
}

function manejarSesionActiva_webphoneConfig($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    Header('Content-Type: application/json');
    $ext = isset($_SESSION['callcenter']['extension']) ? $_SESSION['callcenter']['extension'] : null;
    $config = ($ext !== null && $ext !== '') ? _construirConfiguracionWebphone($ext) : array();
    if (count($config) > 0) {
        $_SESSION['callcenter']['webphone'] = $config;
    }

    if (count($config) == 0) {
        return json_encode(array(
            'status' => FALSE,
            'message' => _tr('No webphone configuration available for this extension'),
        ));
    }

    return json_encode(array(
        'status' => TRUE,
        'config' => $config,
    ));
}

function _manejarSesionActiva_HTML_generarInformacion($smarty, $sDirLocalPlantillas, $infoLlamada, $infoCampania)
{
    $atributos = array();
    if (!isset($infoLlamada['call_attributes']) || !is_array($infoLlamada['call_attributes'])) {
        $infoLlamada['call_attributes'] = array();
    }
    foreach ($infoLlamada['call_attributes'] as $iOrden => $atributo) {
        if (preg_match('|^http(s)?://|', $atributo['value'])) {
        	$atributo['value'] = '<a target="_blank" href="'.$atributo['value'].'">'.$atributo['value'].'</a>';
        } else {
            $atributo['value'] = htmlentities($atributo['value'], ENT_COMPAT, 'UTF-8');
        }
        $atributos[] = $atributo;
    }

    // Caso especial: verificación de etiquetas de contact llamada entrante
    if ($infoLlamada['calltype'] == 'incoming' && count($atributos) == 5) {
    	$n = 5;
        foreach ($atributos as $atributo) {
    		if (in_array($atributo['label'], array('first_name', 'last_name', 'phone', 'cedula_ruc', 'contact_source')))
                $n--;
    	}
        if ($n == 0) {
            $traduccion = array(
                'first_name'    =>  _tr('First name'),
                'last_name'     =>  _tr('Last name'),
                'phone'         =>  _tr('Phone number'),
                'cedula_ruc'    =>  _tr('National ID'),
            );

        	// Se deben copiar los atributos, excepto el contact_source
            $t = array();
            foreach ($atributos as $atributo) {
            	if ($atributo['label'] != 'contact_source') {
            		$atributo['label'] = $traduccion[$atributo['label']];
                    $t[] = $atributo;
            	}
            }
            $atributos = $t;
        }
    }

    // Asignaciones independientes del tipo de llamada
    $smarty->assign(array(
        'LBL_NOMBRE_CAMPANIA'           =>  _tr('Campaign'),
        'LBL_CALL_ID'                   =>  _tr('Internal Call ID'),
        'TEXTO_NOMBRE_CAMPANIA'         =>  (isset($infoCampania['name']) ? $infoCampania['name'] : '(none)'),
        'TEXTO_CALL_ID'                 =>  $infoLlamada['calltype'].'-'.
            (isset($infoLlamada['campaign_id']) ? $infoLlamada['campaign_id'] : 'q'.$infoLlamada['queue']).'-'.
            (isset($infoLlamada['contact_id']) ? 'c'.$infoLlamada['contact_id'] : (isset($infoLlamada['callid']) ? $infoLlamada['callid'] : $infoLlamada['call_id'])),
        'CALLINFO_CALLTYPE'             =>  $infoLlamada['calltype'],
        'LBL_CONTACTO_TELEFONO'         =>  _tr('Phone number'),
        'TEXTO_CONTACTO_TELEFONO'       =>  $infoLlamada['phone'],
    ));

    // Asignaciones específicas para llamadas entrantes
    if ($infoLlamada['calltype'] == 'incoming') {
        $comboContactos = array();
        if (!isset($infoLlamada['matching_contacts']) || !is_array($infoLlamada['matching_contacts'])) {
            $infoLlamada['matching_contacts'] = array();
        }
        foreach ($infoLlamada['matching_contacts'] as $idContacto => $tuplaContacto) {
            $infoContactoViejo = array();
            $sDescripcionContacto = '';
            foreach ($tuplaContacto as $attrContacto) {
                $sDescripcionContacto .= $attrContacto['value'].' ';
                if (in_array($attrContacto['label'], array('first_name', 'last_name', 'cedula_ruc')))
                    $infoContactoViejo[$attrContacto['label']] = $attrContacto['value'];
            }
            if (count($infoContactoViejo) == 3) {
                $comboContactos[$idContacto] = $infoContactoViejo['cedula_ruc'].
                ' - '.$infoContactoViejo['first_name'].' '.$infoContactoViejo['last_name'];
            } else {
                /* TODO: dar formato adecuado para cuando contactos de llamadas
                 * entrantes puedan tener atributos arbitrarios */
                $comboContactos[$idContacto] = $sDescripcionContacto;
            }
        }
        if (count($comboContactos) == 0) {
            $comboContactos[''] = _tr('(no matching contacts)');
        }
        $smarty->assign(array(
            'LBL_CONTACTO_SELECT'       =>  _tr('Contact'),
            'LISTA_CONTACTOS'           =>  $comboContactos,
            'BTN_CONFIRMAR_CONTACTO'    =>  _tr('Confirm contact'),
        ));
    }

    // Asignaciones específicas para llamadas salientes
    if ($infoLlamada['calltype'] == 'outgoing') {

        /* TODO: el siguiente código asume que el atributo 1 es el nombre
         * del cliente. Esta suposición se hereda del callcenter anterior.
         * Se debe de idear un método para dar formato al nombre del cliente
         * a partir de cualquier combinación de columnas */
        $sNombreCliente = isset($infoLlamada['call_attributes'][1])
            ? $infoLlamada['call_attributes'][1]['value']
            : _tr('(unavailable)');

        $smarty->assign(array(
            'LBL_CONTACTO_NOMBRES'          =>  _tr('Names'),
            'TEXTO_CONTACTO_NOMBRES'        =>  $sNombreCliente,
        ));
    }

    $smarty->assign(array(
        'MSG_NO_ATTRIBUTES'         =>  _tr('No information available for this call'),
        'ATRIBUTOS_LLAMADA'         =>  $atributos,
    ));
	return $smarty->fetch("$sDirLocalPlantillas/agent_console_atributos.tpl");
}

// Se usa $infoLlamada['call_survey'] , $infoCampania['forms']
function _manejarSesionActiva_HTML_generarFormulario($smarty, $sDirLocalPlantillas, $infoLlamada, $infoCampania)
{
    $nforms = 0;

    // Se puebla current_value con los valores recogidos previamente, si existen
    if (isset($infoCampania['forms']) && is_array($infoCampania['forms'])) {
        $nforms += count($infoCampania['forms']);
        foreach ($infoCampania['forms'] as $idForm => $tuplaForm) {
            if (isset($infoLlamada['call_survey'][$idForm])) foreach ($tuplaForm['fields'] as $idxCampo => $tuplaCampo) {
                if (isset($infoLlamada['call_survey'][$idForm][$tuplaCampo['id']])) {
                    $infoCampania['forms'][$idForm]['fields'][$idxCampo]['current_value'] =
                        $infoLlamada['call_survey'][$idForm][$tuplaCampo['id']]['value'];
                }
            }
        }
        $smarty->assign('FORMS', $infoCampania['forms']);
    }

    if ($nforms > 0) {
        return $smarty->fetch("$sDirLocalPlantillas/agent_console_formulario.tpl");
    } else {
        return _tr('No forms available for this call');
    }
}

function manejarSesionActiva_ping($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    $gc_maxlifetime = ini_get('session.gc_maxlifetime');
    if ($gc_maxlifetime == "") $gc_maxlifetime = 10 * 60;
    $gc_maxlifetime = (int)$gc_maxlifetime;

    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode(array(
        'statusResponse'    =>  'OK',
        'gc_maxlifetime'    =>  $gc_maxlifetime,
    ));
}

function manejarSesionActiva_agentLogout($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    $respuesta = array(
        'action'    =>  'logged-out',   // logged-out error
        'message'   =>  '(no message)',
    );
    $bExito = $oPaloConsola->logoutAgente();
    if (!$bExito) {
        $respuesta['action'] = 'error';
        $respuesta['message'] = _tr('Error while logging out agent').' - '.$oPaloConsola->errMsg;
    }

    // Se asume que el único error posible en logout es que el agente ya
    // esté deslogoneado.
    $_SESSION['callcenter']['estado_consola'] = 'logged-out';
    $_SESSION['callcenter']['agente'] = NULL;
    $_SESSION['callcenter']['agente_nombre'] = NULL;
    $_SESSION['callcenter']['extension'] = NULL;

    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode($respuesta);
}

function manejarSesionActiva_hangup($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    $respuesta = array(
        'action'    =>  'hangup',
        'message'   =>  '(no message)',
    );
    $bExito = $oPaloConsola->colgarLlamada();
    if (!$bExito) {
        $respuesta['action'] = 'error';
        $respuesta['message'] = _tr('Error while hanging up call').' - '.$oPaloConsola->errMsg;
    }

    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode($respuesta);
}

function manejarSesionActiva_break($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    $respuesta = array(
        'action'    =>  'break',
        'message'   =>  '(no message)',
    );
    $idBreak = getParameter('breakid');
    if (is_null($idBreak) || !ctype_digit($idBreak)) {
    	$respuesta['action'] = 'error';
        $respuesta['message'] = _tr('Invalid or missing break ID');
    } else {
        $bExito = $oPaloConsola->iniciarBreak($idBreak);
        if (!$bExito) {
            $respuesta['action'] = 'error';
            $respuesta['message'] = _tr('Error while starting break').' - '.$oPaloConsola->errMsg;
        }
    }

    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode($respuesta);
}

function manejarSesionActiva_unbreak($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    $respuesta = array(
        'action'    =>  'unbreak',
        'message'   =>  '(no message)',
    );
    $bExito = $oPaloConsola->terminarBreak();
    if (!$bExito) {
        $respuesta['action'] = 'error';
        $respuesta['message'] = _tr('Error while stopping break').' - '.$oPaloConsola->errMsg;
    }

    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode($respuesta);
}

function manejarSesionActiva_transfer($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    $respuesta = array(
        'action'    =>  'transfer',
        'message'   =>  '(no message)',
    );
    $sTransferExt = getParameter('extension');
    if (is_null($sTransferExt) || !ctype_digit($sTransferExt)) {
        $respuesta['action'] = 'error';
        $respuesta['message'] = _tr('Invalid or missing extension to transfer');
    } else {
        $bExito = $oPaloConsola->transferirLlamada($sTransferExt, in_array(getParameter('atxfer'), array('true', 'checked')));
        if (!$bExito) {
            $respuesta['action'] = 'error';
            $respuesta['message'] = _tr('Error while transferring call').' - '.$oPaloConsola->errMsg;
        }
    }

    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode($respuesta);
}

function manejarSesionActiva_confirm_contact($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    $respuesta = array(
        'action'    =>  'confirmed',
        'message'   =>  _tr('Contact successfully confirmed'),
    );
    $idContact = getParameter('id_contact');
    if (is_null($idContact) || !ctype_digit($idContact)) {
        $respuesta['action'] = 'error';
        $respuesta['message'] = _tr('Invalid or missing contact ID');
    } elseif (!isset($estado['callinfo']) || $estado['callinfo']['calltype'] != 'incoming') {
        $respuesta['action'] = 'error';
        $respuesta['message'] = _tr('Agent not handling an incoming call');
    } else {
        $bExito = $oPaloConsola->confirmarContacto($estado['callinfo']['callid'], $idContact);
        if (!$bExito) {
            $respuesta['action'] = 'error';
            $respuesta['message'] = _tr('Error while confirming contact').' - '.$oPaloConsola->errMsg;
        }
    }

    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode($respuesta);
}

function manejarSesionActiva_schedule($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    $respuesta = array(
        'action'    =>  'scheduled',
        'message'   =>  _tr('Call successfully scheduled'),
    );

    /* El orden de prioridad del uso de IDs es: parámetros especificados, luego
     * los parámetros almacenados en la sesión, y por último NULL para usar los
     * parámetros de la llamada activa. */
    $calltype = NULL;
    $callid = NULL;
    if (isset($_SESSION['callcenter']['ultimo_calltype']) &&
        isset($_SESSION['callcenter']['ultimo_callid'])) {
        $calltype = $_SESSION['callcenter']['ultimo_calltype'];
        $callid = $_SESSION['callcenter']['ultimo_callid'];
    }
    if (isset($_POST['calltype']) && isset($_POST['callid'])) {
        $calltype = $_POST['calltype'];
        $callid = $_POST['callid'];
    }

    $infoAgendar = getParameter('data');
    foreach (array('schedule_new_phone', 'schedule_new_name',
        'schedule_use_daterange', 'schedule_use_sameagent',
        'schedule_date_start', 'schedule_date_end', 'schedule_time_start',
        'schedule_time_end') as $k)
        if (!isset($infoAgendar[$k])) $infoAgendar[$k] = NULL;

    $schedule = in_array($infoAgendar['schedule_use_daterange'], array('true', 'checked')) ? array(
        'date_init' =>  $infoAgendar['schedule_date_start'],
        'date_end'  =>  $infoAgendar['schedule_date_end'],
        'time_init' =>  $infoAgendar['schedule_time_start'],
        'time_end'  =>  $infoAgendar['schedule_time_end'],
    ) : NULL;
    $sameagent = in_array($infoAgendar['schedule_use_sameagent'], array('true', 'checked'));
    $newphone = $infoAgendar['schedule_new_phone'];
    $newname = $infoAgendar['schedule_new_name'];

    if (is_array($schedule) && ($schedule['date_init'] == '' || $schedule['date_end'] == '' ||
        $schedule['time_init'] == '' || $schedule['time_end'] == '')) {
        $respuesta = array(
            'action'    =>  'error',
            'message'   =>  _tr('Invalid or incomplete schedule'),
        );
    } else {
        $bExito = $oPaloConsola->agendarLlamada($schedule, $sameagent, $newphone,
            $newname, $calltype, $callid);
        if (!$bExito) {
            $respuesta['action'] = 'error';
            $respuesta['message'] = _tr('Error while scheduling call').' - '.$oPaloConsola->errMsg;
        }
    }
    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode($respuesta);
}

function manejarSesionActiva_saveforms($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    $respuesta = array(
        'action'    =>  'saved',
        'message'   =>  _tr('Form data successfully saved'),
    );

    $formdata = getParameter('data');
    if (!is_array($formdata)) {
        $respuesta = array(
            'action'    =>  'error',
            'message'   =>  _tr('Invalid or incomplete form data'),
        );
    } else {
        $bExito = TRUE;

        $formInfo = array();
        foreach ($formdata as $tupladata) {
            $regs = NULL;
            if (preg_match('/^field-(\d+)-(\d+)$/', $tupladata[0], $regs)) {
                $formInfo[$regs[1]][$regs[2]] = $tupladata[1];
                $_SESSION['callcenter']['ultimo_callsurvey']['call_survey'][$regs[1]][$regs[2]] = array(
                    'label' =>  '', // TODO: asignar desde formulario de campaña
                    'value' =>  $tupladata[1],
                );
            }
        }

        if ($bExito && count($formInfo) > 0) {
            $bExito = $oPaloConsola->guardarDatosFormularios(
                $_SESSION['callcenter']['ultimo_calltype'],
                $_SESSION['callcenter']['ultimo_callid'],
                $formInfo);
            if (!$bExito) {
                $respuesta['action'] = 'error';
                $respuesta['message'] = _tr('Error while saving form data').' - '.$oPaloConsola->errMsg;
            }
        }
    }
    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode($respuesta);
}

function manejarSesionActiva_getdispositions($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    require_once 'modules/campaign_out/libs/paloSantoCallDisposition.class.php';
    $oDB = agent_console_obtenerDBCallCenter();
    $disp = new paloSantoCallDisposition($oDB);
    $disp->ensureSchema();
    $list = $disp->listDispositions(true);
    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode(array(
        'status'       => 'ok',
        'dispositions' => $list,
    ));
}

function manejarSesionActiva_savedisposition($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    require_once 'modules/campaign_out/libs/paloSantoCallDisposition.class.php';
    $respuesta = array('action' => 'saved', 'message' => _tr('Disposition saved'));

    $callId = getParameter('callid');
    $callType = getParameter('calltype');
    $code = getParameter('disposition_code');
    $note = getParameter('disposition_note');

    if (is_null($callId) || !ctype_digit("$callId")) {
        $respuesta = array('action' => 'error', 'message' => _tr('Invalid call ID'));
    } elseif (!in_array($callType, array('incoming', 'outgoing'), true)) {
        $respuesta = array('action' => 'error', 'message' => _tr('Invalid call type'));
    } elseif (trim((string)$code) === '') {
        $respuesta = array('action' => 'error', 'message' => _tr('Disposition is required'));
    } else {
        $oDB = agent_console_obtenerDBCallCenter();
        $disp = new paloSantoCallDisposition($oDB);
        $disp->ensureSchema();
        $agent = isset($_SESSION['callcenter']['agente']) ? $_SESSION['callcenter']['agente'] : '';
        if (!$disp->saveCallDisposition((int)$callId, $callType, $code, $note, $agent)) {
            $respuesta = array('action' => 'error', 'message' => $disp->errMsg);
        }
    }

    $json = new Services_JSON();
    Header('Content-Type: application/json');
    return $json->encode($respuesta);
}

function manejarSesionActiva_searchContact($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    require_once "modules/$module_name/libs/paloSantoCampaignContactSearch.class.php";

    $phone = trim((string)getParameter('phone'));
    $campaignId = getParameter('campaign_id');
    $campaignId = ($campaignId === '' || $campaignId === 'null' || is_null($campaignId))
        ? NULL : (int)$campaignId;

    $campaignIds = agent_console_resolverCampanhasBusca($oPaloConsola, $estado, $campaignId);

    $oDB = agent_console_obtenerDBCallCenter();
    $searcher = new paloSantoCampaignContactSearch($oDB);
    $contacts = $searcher->buscarPorTelefone($campaignIds, $phone);

    $json = new Services_JSON();
    Header('Content-Type: application/json');
    if (count($contacts) === 0 && $searcher->errMsg !== '') {
        return $json->encode(array(
            'status'    =>  'error',
            'message'   =>  $searcher->errMsg,
            'contacts'  =>  array(),
        ));
    }

    return $json->encode(array(
        'status'    =>  count($contacts) > 0 ? 'success' : 'empty',
        'message'   =>  count($contacts) > 0
            ? ''
            : _tr('No contact found for this phone in your campaign'),
        'contacts'  =>  $contacts,
    ));
}

function manejarSesionActiva_refreshCallPanel($module_name, $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    $json = new Services_JSON();
    Header('Content-Type: application/json');
    $respuesta = array();

    $sAgente = $_SESSION['callcenter']['agente'];
    $sExtension = $_SESSION['callcenter']['extension'];
    if (is_null($oPaloConsola)) {
        $oPaloConsola = new PaloSantoConsola($sAgente);
    }
    $estado = $oPaloConsola->estadoAgenteLogoneado($sExtension);

    if ($estado['estadofinal'] != 'logged-in') {
        if (!is_null($oPaloConsola)) {
            $oPaloConsola->desconectarTodo();
        }
        return $json->encode(array(array('event' => 'logged-out')));
    }

    @session_start();
    if (!is_null($estado['callinfo'])) {
        if (empty($_SESSION['callcenter']['active_call_seq'])) {
            _agent_console_assegurarSecuenciaChamadaActiva(FALSE);
        }
        $respuesta[] = _agent_console_construirPainelLlamadaActiva(
            $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado['callinfo']);
    } elseif (!empty($_SESSION['callcenter']['active_call_seq'])) {
        _agent_console_limparSecuenciaChamadaActiva();
    }

    if (!is_null($oPaloConsola)) {
        $oPaloConsola->desconectarTodo();
    }

    return $json->encode($respuesta);
}

function manejarSesionActiva_checkStatus($module_name, $smarty,
    $sDirLocalPlantillas, $oPaloConsola, $estado)
{
    _debug(__FUNCTION__.' start');

    $respuesta = array();

    ignore_user_abort(true);
    set_time_limit(0);

    $sNombrePausa = NULL;
    $iDuracionLlamada = NULL;
    $iDuracionPausa = $iDuracionPausaActual = NULL;

    $estadoCliente = getParameter('clientstate');
    _debug(__FUNCTION__.' before sanitizing clientstate='.print_r($estadoCliente, TRUE));

    // Validación del estado del cliente:
    // onhold break_id calltype campaign_id callid
    $estadoCliente['onhold'] = isset($estadoCliente['onhold'])
        ? ($estadoCliente['onhold'] == 'true')
        : false;
    foreach (array('break_id', 'calltype', 'campaign_id', 'callid', 'callnumber', 'linkstart', 'remote_channel', 'uniqueid', 'call_seq') as $k) {
        if (!isset($estadoCliente[$k]) || $estadoCliente[$k] == 'null' || $estadoCliente[$k] == '')
            $estadoCliente[$k] = NULL;
    }
    $estadoCliente['panel_loaded'] = isset($estadoCliente['panel_loaded'])
        ? ($estadoCliente['panel_loaded'] === true || $estadoCliente['panel_loaded'] === 'true' || $estadoCliente['panel_loaded'] === 1 || $estadoCliente['panel_loaded'] === '1')
        : false;
    if (is_null($estadoCliente['calltype'])) {
        $estadoCliente['campaign_id'] = $estadoCliente['callid'] = NULL;
        $estadoCliente['callnumber'] = $estadoCliente['linkstart'] = NULL;
        $estadoCliente['remote_channel'] = $estadoCliente['uniqueid'] = NULL;
        $estadoCliente['call_seq'] = NULL;
        $estadoCliente['panel_loaded'] = FALSE;
    } elseif (is_null($estadoCliente['callid'])
        && empty($estadoCliente['callnumber'])
        && empty($estadoCliente['linkstart'])
        && empty($estadoCliente['remote_channel'])
        && empty($estadoCliente['uniqueid'])) {
        $estadoCliente['campaign_id'] = $estadoCliente['calltype'] = NULL;
    }
    $estadoCliente = _agent_console_normalizarEstadoLlamadaCliente($estadoCliente);
    $estadoCliente['waitingcall'] = isset($estadoCliente['waitingcall'])
        ? ($estadoCliente['waitingcall'] == 'true')
        : false;

    _debug(__FUNCTION__.' after sanitizing clientstate='.print_r($estadoCliente, TRUE));

    // Modo a funcionar: Long-Polling, o Server-sent Events
    $sModoEventos = getParameter('serverevents');
    $bSSE = (!is_null($sModoEventos) && $sModoEventos);
    if ($bSSE) {
        Header('Content-Type: text/event-stream');
        printflush("retry: 5000\n");
    } else {
    	Header('Content-Type: application/json');
    }

    _debug(__FUNCTION__.' using Server-sent Events: '.($bSSE ? 'YES' : 'NO'));
    _debug(__FUNCTION__.' server state for agent='.print_r($estado, TRUE));

    // Respuesta inmediata si el agente ya no está logoneado
    if ($estado['estadofinal'] != 'logged-in') {
        // Respuesta inmediata si el agente ya no está logoneado
        $respuesta[] = array(
            'event' =>  'logged-out',
        );
        jsonflush($bSSE, $respuesta);
        _debug(__FUNCTION__.' agent not logged-in, aborting.');
        return;
    }

    // Verificación de la consistencia del estado de break
    if (!is_null($estado['pauseinfo'])) {
        $sNombrePausa = $estado['pauseinfo']['pausename'];
        $iDuracionPausaActual = time() - strtotime($estado['pauseinfo']['pausestart']);
        $iDuracionPausa = $iDuracionPausaActual + $_SESSION['callcenter']['break_acumulado'];
    } else {
        /* Si esta condición se cumple, entonces se ha perdido el evento
         * pauseexit durante la espera en manejarSesionActiva_checkStatus().
         * Se hace la suposición de que el refresco ocurre poco después de
         * que termina el break, y que por lo tanto el error al usar time()
         * como fin del break es pequeño.
         */
        if (!is_null($_SESSION['callcenter']['break_iniciado'])) {
           $_SESSION['callcenter']['break_acumulado'] += time() - strtotime($_SESSION['callcenter']['break_iniciado']);
        }
        $_SESSION['callcenter']['break_iniciado'] = NULL;
    }
    if (!is_null($estado['pauseinfo']) &&
        (is_null($estadoCliente['break_id']) || $estadoCliente['break_id'] != $estado['pauseinfo']['pauseid'])) {
        // La consola debe de entrar en break
        $respuesta[] = construirRespuesta_breakenter($estado['pauseinfo']['pauseid']);
        _debug(__FUNCTION__.' initial: agent has entered break');
    } elseif (!is_null($estadoCliente['break_id']) && is_null($estado['pauseinfo'])) {
        // La consola debe de salir del break
        $respuesta[] = construirRespuesta_breakexit();
        _debug(__FUNCTION__.' initial: agent has exited break');
    }

    // Verificación de la consistencia del estado de hold
    if (!$estadoCliente['onhold'] && $estado['onhold']) {
        // La consola debe de entrar en hold
        $respuesta[] = construirRespuesta_holdenter();
        _debug(__FUNCTION__.' initial: agent has entered hold');
    } elseif ($estadoCliente['onhold'] && !$estado['onhold']) {
        // La consola debe de salir de hold
        $respuesta[] = construirRespuesta_holdexit();
        _debug(__FUNCTION__.' initial: agent has exited break');
    }

    if (!is_null($estado['callinfo'])) {
        $iDuracionLlamada = time() - strtotime($estado['callinfo']['linkstart']);
    }

    // Verificación de atención a llamada
    @session_start();
    if (!is_null($estado['callinfo'])) {
        if (empty($_SESSION['callcenter']['active_call_seq'])) {
            _agent_console_assegurarSecuenciaChamadaActiva(FALSE);
        }
        if (_agent_console_clientePrecisaPainelChamada($estadoCliente, $estado['callinfo'])) {
            $respuesta[] = _agent_console_construirPainelLlamadaActiva(
                $smarty, $sDirLocalPlantillas, $oPaloConsola, $estado['callinfo']);
            _debug(__FUNCTION__.' initial: agent has received call');
        }
    } elseif (!is_null($estadoCliente['calltype']) && is_null($estado['callinfo'])) {
        $callinfoEncerrada = array(
            'calltype'      =>  $estadoCliente['calltype'],
            'campaign_id'   =>  $estadoCliente['campaign_id'],
            'callid'        =>  $estadoCliente['callid'],
            'callnumber'    =>  $estadoCliente['callnumber'],
            'linkstart'     =>  $estadoCliente['linkstart'],
            'remote_channel'=>  $estadoCliente['remote_channel'],
            'uniqueid'      =>  $estadoCliente['uniqueid'],
            'call_seq'      =>  isset($estadoCliente['call_seq']) ? $estadoCliente['call_seq'] : NULL,
        );
        _agent_console_limparSecuenciaChamadaActiva();
        $respuesta[] = construirRespuesta_agentunlinked($callinfoEncerrada);
        _debug(__FUNCTION__.' initial: agent has ended call');
    }

    // Verificación de espera de llamada
    if (!is_null($estado['waitedcallinfo']) && !$estadoCliente['waitingcall']) {
        $respuesta[] = construirRespuesta_waitingenter($oPaloConsola, $estado['waitedcallinfo']);
        _debug(__FUNCTION__.' initial: agent is waiting for manual call');
    } elseif (is_null($estado['waitedcallinfo']) && $estadoCliente['waitingcall']) {
        $respuesta[] = construirRespuesta_waitingexit();
        _debug(__FUNCTION__.' initial: agent stops waiting for manual call');
    }

    _debug(__FUNCTION__.' initial list of changes: '.print_r($respuesta, TRUE));

    // Ciclo de verificación para Server-sent Events
    $sAgente = $_SESSION['callcenter']['agente'];
    $iTimeoutPoll = $oPaloConsola->recomendarIntervaloEsperaAjax();
    $bReinicioSesion = FALSE;
    do {
        $oPaloConsola->desconectarEspera();

        // Se inicia espera larga con el navegador...
        session_commit();
        $iTimestampInicio = time();

        $respuestaEventos = array();

        $oPaloConsola->pingAgente();
        while (connection_status() == CONNECTION_NORMAL &&
            count($respuestaEventos) <= 0
            && time() - $iTimestampInicio <  $iTimeoutPoll) {

            $listaEventos = $oPaloConsola->esperarEventoSesionActiva();
            if (is_null($listaEventos)) {
                // Ocurrió una excepción al esperar eventos
                @session_start();

                $respuesta[] = array(
                    'event' =>  'logged-out',
                );

                // Eliminar la información de login
                $_SESSION['callcenter'] = generarEstadoInicial();
                $bReinicioSesion = TRUE;
                break;
            }

            foreach ($listaEventos as $evento) switch ($evento['event']) {
            case 'agentloggedout':
                // Reiniciar la sesión para poder modificar las variables
                @session_start();

                $respuesta[] = array(
                    'event' =>  'logged-out',
                );

                // Eliminar la información de login
                $_SESSION['callcenter'] = generarEstadoInicial();
                $bReinicioSesion = TRUE;
                break;
            case 'pausestart':
                if (!(isset($evento['agent_number']) && _esMismoAgente($evento['agent_number'], $sAgente))) break;
                unset($respuestaEventos[$evento['pause_class']]);
                switch ($evento['pause_class']) {
                case 'break':
                    if (is_null($estadoCliente['break_id']) ||
                        $estadoCliente['break_id'] != $evento['pause_type']) {
                        $sNombrePausa = $evento['pause_name'];
                        $respuestaEventos['break'] = construirRespuesta_breakenter($evento['pause_type']);
                    }
                    @session_start();
                    $iDuracionPausaActual = time() - strtotime($evento['pause_start']);
                    $iDuracionPausa = $iDuracionPausaActual + $_SESSION['callcenter']['break_acumulado'];
                    $_SESSION['callcenter']['break_iniciado'] = $evento['pause_start'];
                    break;
                case 'hold':
                    if (!$estadoCliente['onhold']) {
                        $respuestaEventos['hold'] = construirRespuesta_holdenter();
                    }
                    break;
                }
                break;
            case 'pauseend':
                if (!(isset($evento['agent_number']) && _esMismoAgente($evento['agent_number'], $sAgente))) break;
                unset($respuestaEventos[$evento['pause_class']]);
                switch ($evento['pause_class']) {
                case 'break':
                    if (!is_null($estadoCliente['break_id'])) {
                        $respuestaEventos['break'] = construirRespuesta_breakexit();
                    }
                    @session_start();
                    if (!is_null($_SESSION['callcenter']['break_iniciado'])) {
                        $_SESSION['callcenter']['break_acumulado'] += $evento['pause_duration'];
                        $_SESSION['callcenter']['break_iniciado'] = NULL;
                    }
                    break;
                case 'hold':
                    if ($estadoCliente['onhold']) {
                        $respuestaEventos['hold'] = construirRespuesta_holdexit();
                    }
                    break;
                }
                break;
            case 'agentlinked':
                if (!(isset($evento['agent_number']) && _esMismoAgente($evento['agent_number'], $sAgente))) break;
                /* Actualizar la interfaz si entra una nueva llamada, o si
                 * la llamada activa anterior es reemplazada. */
                $nuevoEstado = array(
                    'calltype'      =>  $evento['call_type'],
                    'campaign_id'   =>  $evento['campaign_id'],
                    'linkstart'     =>  $evento['datetime_linkstart'],
                    'callid'        =>  $evento['call_id'],
                    'callnumber'    =>  $evento['phone'],
                    'remote_channel'=>  isset($evento['remote_channel']) ? $evento['remote_channel'] : NULL,
                    'uniqueid'      =>  isset($evento['uniqueid']) ? $evento['uniqueid'] : NULL,
                );
                // Evento ECCP agentlinked sempre indica novo atendimento — atualizar painel.
                @session_start();
                _agent_console_assegurarSecuenciaChamadaActiva(TRUE);
                $iDuracionLlamada = time() - strtotime($nuevoEstado['linkstart']);

                _agent_console_agregarEventoLlamada(
                    $respuestaEventos,
                    _agent_console_construirPainelLlamadaActiva(
                        $smarty, $sDirLocalPlantillas, $oPaloConsola, $nuevoEstado, $evento));

                // Si la llamada fue enlazada, entonces ya no está esperando
                if ($estadoCliente['waitingcall']) {
                    $respuestaEventos['waitingcall'] = construirRespuesta_waitingexit();
                }
                break;
            case 'agentunlinked':
                if (!(isset($evento['agent_number']) && _esMismoAgente($evento['agent_number'], $sAgente))) break;
                $callinfoEvento = _agent_console_callinfoDesdeEvento($evento);
                @session_start();
                $callinfoEvento = _agent_console_enriquecerCallinfoDesdeEstado($callinfoEvento, $estadoCliente);
                if (!empty($_SESSION['callcenter']['active_call_seq'])
                    && empty($callinfoEvento['call_seq'])) {
                    $callinfoEvento['call_seq'] = (int)$_SESSION['callcenter']['active_call_seq'];
                }
                if (is_null($estadoCliente['calltype'])
                    || _agent_console_esMismaLlamadaActiva($estadoCliente, $callinfoEvento)) {
                    _agent_console_limparSecuenciaChamadaActiva();
                }
                // Sempre enviar dados da chamada encerrada para classificação no cliente.
                _agent_console_agregarEventoLlamada(
                    $respuestaEventos,
                    construirRespuesta_agentunlinked($callinfoEvento));
                break;
            case 'schedulecallstart':
                if (!(isset($evento['agent_number']) && _esMismoAgente($evento['agent_number'], $sAgente))) break;
                if (!$estadoCliente['waitingcall']) {
                    $respuestaEventos['waitingcall'] = construirRespuesta_waitingenter($oPaloConsola, array(
                        'calltype'          => $evento['calltype'],
                        'campaign_id'       => $evento['campaign_id'],
                        'callid'            => $evento['call_id'],
                        //'status'            => $evento['new_status'],
                    ));
                }
                break;
            case 'schedulecallfailed':
                if (!(isset($evento['agent_number']) && _esMismoAgente($evento['agent_number'], $sAgente))) break;
                if ($estadoCliente['waitingcall']) {
                    $respuestaEventos['waitingcall'] = construirRespuesta_waitingexit();
                }
                break;
            case 'callprogress':
                if (!in_array($evento['new_status'], array('Ringing', 'OnQueue', 'Dialing'), TRUE)) break;
                if ($evento['call_type'] != 'outgoing') break;
                $callinfoProgress = _agent_console_callinfoDesdeEvento($evento);
                if (!is_null($estadoCliente['calltype'])
                    && _agent_console_esMismaLlamadaActiva($estadoCliente, $callinfoProgress)) {
                    break;
                }

                @session_start();
                _agent_console_assegurarSecuenciaChamadaActiva(TRUE);

                $respuestaEventos['callprefetch'] = construirRespuesta_callprefetch(
                    $smarty, $sDirLocalPlantillas, $oPaloConsola,
                    $evento['call_type'],
                    $evento['campaign_id'],
                    $evento['call_id'],
                    $evento['phone']);
                break;
            }
        } // while(...)

        // Break/hold/waitingcall permanecem únicos; llamadas podem ser múltiplas no mesmo poll.
        if (isset($respuestaEventos['break'])) $respuesta[] = $respuestaEventos['break'];
        if (isset($respuestaEventos['hold'])) $respuesta[] = $respuestaEventos['hold'];
        if (isset($respuestaEventos['callprefetch'])) $respuesta[] = $respuestaEventos['callprefetch'];
        if (!empty($respuestaEventos['llamadas']) && is_array($respuestaEventos['llamadas'])) {
            foreach (_agent_console_ordenarEventosLlamada($respuestaEventos['llamadas']) as $eventoLlamada) {
                $respuesta[] = $eventoLlamada;
            }
        }
        if (isset($respuestaEventos['waitingcall'])) $respuesta[] = $respuestaEventos['waitingcall'];

        // Acumular todos los eventos que no deben de ser únicos
        if (isset($respuestaEventos['other'])) $respuesta = array_merge($respuesta, $respuestaEventos['other']);

        // Agregar los textos a cambiar en la interfaz
        $sDescInicial = describirEstadoBarra($estadoCliente);
        foreach ($respuesta as $evento) switch ($evento['event']) {
        case 'holdenter':
            $estadoCliente['onhold'] = TRUE;
            break;
        case 'holdexit':
            $estadoCliente['onhold'] = FALSE;
            break;
        case 'breakenter':
            $estadoCliente['break_id'] = $evento['break_id'];
            break;
        case 'breakexit':
            $estadoCliente['break_id'] = NULL;
            break;
        case 'agentlinked':
            $estadoCliente['calltype'] = $evento['calltype'];
            $estadoCliente['campaign_id'] = $evento['campaign_id'];
            $estadoCliente['callid'] = $evento['callid'];
            $estadoCliente['callnumber'] = isset($evento['callnumber']) ? $evento['callnumber'] : NULL;
            $estadoCliente['linkstart'] = isset($evento['linkstart']) ? $evento['linkstart'] : NULL;
            $estadoCliente['remote_channel'] = isset($evento['remote_channel']) ? $evento['remote_channel'] : NULL;
            $estadoCliente['uniqueid'] = isset($evento['uniqueid']) ? $evento['uniqueid'] : NULL;
            $estadoCliente['call_seq'] = isset($evento['call_seq']) ? (int)$evento['call_seq'] : NULL;
            $estadoCliente['panel_loaded'] = TRUE;
            break;
        case 'agentunlinked':
            $estadoCliente['calltype'] = NULL;
            $estadoCliente['campaign_id'] = NULL;
            $estadoCliente['callid'] = NULL;
            $estadoCliente['callnumber'] = NULL;
            $estadoCliente['linkstart'] = NULL;
            $estadoCliente['remote_channel'] = NULL;
            $estadoCliente['uniqueid'] = NULL;
            $estadoCliente['call_seq'] = NULL;
            $estadoCliente['panel_loaded'] = FALSE;
            break;
        case 'waitingenter':
            $estadoCliente['waitingcall'] = TRUE;
            break;
        case 'waitingexit':
            $estadoCliente['waitingcall'] = FALSE;
            break;
        default:
            _debug(__FUNCTION__.' '.$evento['event'].': does not modify clientstate');
            break;
        }
        $sDescFinal = describirEstadoBarra($estadoCliente);
        $iPosEvento = count($respuesta) - 1;
        _debug(__FUNCTION__.' old barstate '.$sDescInicial.' new barstate '.$sDescFinal);
        if ($iPosEvento >= 0 && $sDescInicial != $sDescFinal) switch ($sDescFinal) {
        case 'llamada':
            $respuesta[$iPosEvento]['txt_estado_agente_inicial'] = _tr('Connected to call');
            $respuesta[$iPosEvento]['class_estado_agente_inicial'] = 'issabel-callcenter-class-estado-activo';
            $respuesta[$iPosEvento]['timer_seconds'] = $iDuracionLlamada;
            break;
        case 'break':
            $respuesta[$iPosEvento]['txt_estado_agente_inicial'] = _tr('On break').': '.$sNombrePausa;
            $respuesta[$iPosEvento]['class_estado_agente_inicial'] = 'issabel-callcenter-class-estado-break';
            $respuesta[$iPosEvento]['timer_seconds'] = $iDuracionPausa;
            break;
        case 'esperando':
            $respuesta[$iPosEvento]['txt_estado_agente_inicial'] = _tr('Waiting for call');
            $respuesta[$iPosEvento]['class_estado_agente_inicial'] = 'issabel-callcenter-class-estado-esperando';
            $respuesta[$iPosEvento]['timer_seconds'] = '';
            break;
        case 'ocioso':
            $respuesta[$iPosEvento]['txt_estado_agente_inicial'] = _tr('No active call');
            $respuesta[$iPosEvento]['class_estado_agente_inicial'] = 'issabel-callcenter-class-estado-ocioso';
            $respuesta[$iPosEvento]['timer_seconds'] = '';
            break;
        }

        jsonflush($bSSE, $respuesta);

        $respuesta = array();

    } while($bSSE && !$bReinicioSesion && connection_status() == CONNECTION_NORMAL);
    $oPaloConsola->desconectarTodo();
}

function jsonflush($bSSE, $respuesta)
{
    $json = new Services_JSON();
    $r = $json->encode($respuesta);
    if ($bSSE)
        printflush("data: $r\n\n");
    else printflush($r);
}

function printflush($s)
{
    print $s;
    ob_flush();
    flush();
    _debug('json: '.$s);
}

/*
 * La barra de color de la interfaz debe terminar en uno de tres estados:
 * llamada, break, ocioso.
 */
function describirEstadoBarra($estado)
{
    if (!is_null($estado['calltype']))
        return 'llamada';
    if ($estado['waitingcall'])
        return 'esperando';
    if (!is_null($estado['break_id']))
        return 'break';
    return 'ocioso';
}

function construirRespuesta_breakenter($pause_id)
{
    return array(
        'event'                     =>  'breakenter',
        'break_id'                  =>  $pause_id,

        // Etiquetas a modificar en la interfaz
        'txt_btn_break' =>              _tr('End Break'),
    );
}

function construirRespuesta_breakexit()
{
    return array(
        'event'                     =>  'breakexit',

        // Etiquetas a modificar en la interfaz
        'txt_btn_break'             =>  _tr('Take Break'),
    );
}

function construirRespuesta_holdenter()
{
    return array(
        'event'         =>  'holdenter',

        // Etiquetas a modificar en la interfaz
        'txt_btn_hold' =>  _tr('End Hold'),
    );
}

function construirRespuesta_holdexit()
{
    return array(
        'event'         =>  'holdexit',

        // Etiquetas a modificar en la interfaz
        'txt_btn_hold' =>  _tr('Hold'),
    );
}

function construirRespuesta_agentlinked($smarty, $sDirLocalPlantillas,
    $oPaloConsola, $callinfo, $infoLlamada, &$infoCampania)
{
    foreach (array('calltype', 'campaign_id', 'callid', 'callnumber',
        'agent_number', 'remote_channel', 'uniqueid') as $k) {
        if (!isset($infoLlamada[$k]) && isset($callinfo[$k]))
            $infoLlamada[$k] = $callinfo[$k];
    }
    if ($callinfo['calltype'] == 'incoming' && is_null($callinfo['campaign_id'])) {
        $infoCampania['queue'] = $infoLlamada['queue'];
        $infoCampania['script'] = $oPaloConsola->leerScriptCola($infoCampania['queue']);
        $infoCampania['forms'] = NULL;
    }
    if (is_null($infoCampania['script']) || $infoCampania['script'] == '')
        $infoCampania['script'] = _tr('(No script available)');

    // Variables de canal de la llamada activa
    $chanvars = $oPaloConsola->leerVariablesCanalLlamadaActiva();

    // Fecha completa de la llamada
    $iDuracionLlamada = time() - strtotime($callinfo['linkstart']);
    $vivoEndereco = _agent_console_extrairEnderecoViabilidade($infoLlamada);

    // La consola empezó a atender a una llamada
    $registroCambio = array(
        'event'                 =>  'agentlinked',
        'calltype'              =>  $callinfo['calltype'],
        'campaign_id'           =>  $callinfo['campaign_id'],
        'callid'                =>  $callinfo['callid'],
        'callnumber'            =>  $callinfo['callnumber'],
        'linkstart'             =>  isset($callinfo['linkstart']) ? $callinfo['linkstart'] : NULL,
        'remote_channel'        =>  isset($callinfo['remote_channel']) ? $callinfo['remote_channel'] : NULL,
        'uniqueid'              =>  isset($callinfo['uniqueid']) ? $callinfo['uniqueid'] : NULL,
        'call_seq'              =>  isset($_SESSION['callcenter']['active_call_seq'])
            ? (int)$_SESSION['callcenter']['active_call_seq'] : 0,
        'txt_contacto_telefono' =>  $callinfo['callnumber'],
        'vivo_cep'              =>  $vivoEndereco['cep'],
        'vivo_numero'           =>  $vivoEndereco['numero'],
        'cronometro'            =>  sprintf('%02d:%02d:%02d', ($iDuracionLlamada - ($iDuracionLlamada % 3600)) / 3600, (($iDuracionLlamada - ($iDuracionLlamada % 60)) / 60) % 60, $iDuracionLlamada % 60),
        'llamada_informacion'   =>  _manejarSesionActiva_HTML_generarInformacion($smarty, $sDirLocalPlantillas, $infoLlamada, $infoCampania),
        'llamada_formulario'    =>  _manejarSesionActiva_HTML_generarFormulario($smarty, $sDirLocalPlantillas, $infoLlamada, $infoCampania),
        'llamada_script'        =>  $infoCampania['script'],
        'urlopentype'           =>  isset($infoCampania['urlopentype']) ? $infoCampania['urlopentype'] : NULL,
        'urldescription'        =>  isset($infoCampania['urldescription']) ? $infoCampania['urldescription'] : NULL,
        'url'                   =>  NULL,
        'urlopentype2'          =>  isset($infoCampania['urlopentype2']) ? $infoCampania['urlopentype2'] : NULL,
        'urldescription2'       =>  isset($infoCampania['urldescription2']) ? $infoCampania['urldescription2'] : NULL,
        'url2'                  =>  NULL,
        'urlopentype3'          =>  isset($infoCampania['urlopentype3']) ? $infoCampania['urlopentype3'] : NULL,
        'urldescription3'       =>  isset($infoCampania['urldescription3']) ? $infoCampania['urldescription3'] : NULL,
        'url3'                  =>  NULL,
    );

    if (isset($infoCampania['urltemplate']) && !is_null($infoCampania['urltemplate'])) {
        $registroCambio['url'] = construirUrlExterno($infoCampania['urltemplate'], $infoLlamada, $chanvars);
    }
    if (isset($infoCampania['urltemplate2']) && !is_null($infoCampania['urltemplate2'])) {
        $registroCambio['url2'] = construirUrlExterno($infoCampania['urltemplate2'], $infoLlamada, $chanvars);
    }
    if (isset($infoCampania['urltemplate3']) && !is_null($infoCampania['urltemplate3'])) {
        $registroCambio['url3'] = construirUrlExterno($infoCampania['urltemplate3'], $infoLlamada, $chanvars);
    }

    // Asignaciones específicas para llamadas entrantes
    if ($callinfo['calltype'] == 'incoming') {
        $comboContactos = array();
        if (!isset($infoLlamada['matching_contacts']) || !is_array($infoLlamada['matching_contacts'])) {
            $infoLlamada['matching_contacts'] = array();
        }
        foreach ($infoLlamada['matching_contacts'] as $idContacto => $tuplaContacto) {
            $infoContactoViejo = array();
            $sDescripcionContacto = '';
            foreach ($tuplaContacto as $attrContacto) {
                $sDescripcionContacto .= $attrContacto['value'].' ';
                if (in_array($attrContacto['label'], array('first_name', 'last_name', 'cedula_ruc')))
                    $infoContactoViejo[$attrContacto['label']] = $attrContacto['value'];
            }
            if (count($infoContactoViejo) == 3) {
                $sDescripcionContacto = $infoContactoViejo['cedula_ruc'].
                    ' - '.$infoContactoViejo['first_name'].' '.$infoContactoViejo['last_name'];
            } else {
                /* TODO: dar formato adecuado para cuando contactos de llamadas
                 * entrantes puedan tener atributos arbitrarios */

            }

            /* El htmlentities de clave y valor es necesario porque del lado
             * Javascript, se usa concatenación directa de cadenas, porque el
             * objeto option devuelto por createElement no muestra la etiqueta
             * en IE6. Si se descubre la manera de hacerlo, hay que deshacer
             * el htmlentities aquí. */
            $comboContactos[htmlentities($idContacto, ENT_COMPAT, 'UTF-8')] =
                htmlentities($sDescripcionContacto, ENT_COMPAT, 'UTF-8');
        }
        if (count($comboContactos) == 0) {
            $comboContactos['x'] = htmlentities(_tr('(no matching contacts)'), ENT_COMPAT, 'UTF-8');
        }

        $registroCambio['lista_contactos'] = $comboContactos;
        $registroCambio['puede_confirmar_contacto'] = (count($comboContactos) > 1);
    }

    // Asignaciones específicas para llamadas salientes
    if ($callinfo['calltype'] == 'outgoing') {

        /* TODO: el siguiente código asume que el atributo 1 es el nombre
         * del cliente. Esta suposición se hereda del callcenter anterior.
         * Se debe de idear un método para dar formato al nombre del cliente
         * a partir de cualquier combinación de columnas */
        $sNombreCliente = isset($infoLlamada['call_attributes'][1])
            ? $infoLlamada['call_attributes'][1]['value']
            : _tr('(unavailable)');

        $registroCambio['txt_contacto_nombres'] = $sNombreCliente;
    }

    return $registroCambio;
}

function construirRespuesta_agentunlinked($callinfo = NULL)
{
    $registro = array(
        'event'     =>  'agentunlinked',
    );
    if (is_array($callinfo)) {
        foreach (array(
            'calltype', 'campaign_id', 'callid', 'callnumber',
            'linkstart', 'remote_channel', 'uniqueid', 'call_seq',
        ) as $k) {
            if (isset($callinfo[$k]) && $callinfo[$k] !== '' && $callinfo[$k] !== NULL) {
                $registro[$k] = $callinfo[$k];
            }
        }
    }
    return $registro;
}

function construirRespuesta_waitingenter($oPaloConsola, $waitedcallinfo)
{
    $registroCambio = array(
        'event'             =>  'waitingenter',
        'urlopentype'       =>  NULL,
        'urldescription'    =>  NULL,
        'url'               =>  NULL,
        'urlopentype2'      =>  NULL,
        'urldescription2'   =>  NULL,
        'url2'              =>  NULL,
        'urlopentype3'      =>  NULL,
        'urldescription3'   =>  NULL,
        'url3'              =>  NULL,
        // Etiquetas a modificar en la interfaz
        //'txt_btn_hold' =>  _tr('End Hold'),
    );

    return $registroCambio;
}

function construirRespuesta_waitingexit()
{
    return array(
        'event'         =>  'waitingexit',

        // Etiquetas a modificar en la interfaz
        //'txt_btn_hold' =>  _tr('Hold'),
    );
}

function construirUrlExterno($s, $infoLlamada, $chanvars)
{
    $reemplazos = array(
        '{__AGENT_NUMBER__}'    =>  (isset($infoLlamada['agent_number'])
                ? $infoLlamada['agent_number'] : ''),
        '{__REMOTE_CHANNEL__}'  =>  (isset($infoLlamada['remote_channel'])
                ? $infoLlamada['remote_channel'] : ''),
        '{__CALL_TYPE__}'       =>  $infoLlamada['calltype'],
        '{__CAMPAIGN_ID__}'     =>  $infoLlamada['campaign_id'],
        '{__CALL_ID__}'         =>  $infoLlamada['callid'],
        '{__PHONE__}'           =>  $infoLlamada['callnumber'],
        '{__UNIQUEID__}'        =>  $infoLlamada['uniqueid'],
        '{__AGENT__}'           =>  trim(substr($_SESSION['callcenter']['agente_nombre'], strpos($_SESSION['callcenter']['agente_nombre'], '-') +1)),
    );
    if (is_array($chanvars)) foreach ($chanvars as $k => $v) {
    	$reemplazos['{'.$k.'}'] = $v;
    }
    if (isset($infoLlamada['call_attributes'])) foreach ($infoLlamada['call_attributes'] as $tupla) {
        $reemplazos['{'.$tupla['label'].'}'] = $tupla['value'];
    }
    foreach ($reemplazos as $k => $v) {
        $s = str_replace($k, urlencode($v), $s);
    }
    return $s;
}

function _normalizarAgente($agente)
{
    if (is_null($agente)) return NULL;
    $agente = trim((string)$agente);
    if ($agente === '') return NULL;

    if (preg_match('|^(\w+)/(\d+)$|', $agente, $regs)) return $regs[2];
    if (preg_match('/^\d+$/', $agente)) return $agente;
    if (preg_match('/(\d+)$/', $agente, $regs)) return $regs[1];
    return $agente;
}

function _esMismoAgente($agenteEvento, $agenteSessao)
{
    $a = _normalizarAgente($agenteEvento);
    $b = _normalizarAgente($agenteSessao);
    if (is_null($a) || is_null($b)) return FALSE;
    return $a === $b;
}

?>
