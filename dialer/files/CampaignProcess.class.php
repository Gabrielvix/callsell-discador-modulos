<?php
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 1.2-2                                               |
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
  $Id: DialerProcess.class.php,v 1.48 2009/03/26 13:46:58 alex Exp $ */

// Número mínimo de muestras para poder confiar en predicciones de marcador
define('MIN_MUESTRAS', 10);
define('INTERVALO_REVISION_CAMPANIAS', 3);
define('PREDICTIVE_AMD_MAX_PIPELINE', 1);
// Fallback quando max_canales da campanha não está configurado.
define('PREDICTIVE_AMD_MAX_CANALES', 1);
// Inicia antecipação AMD quando a conversa ativa atinge esta fração do promedio (0.85 = 85%).
define('PREDICTIVE_AMD_ANTICIPATION_RATIO', 0.85);
// Promedio mínimo usado na antecipação quando a campanha ainda não tem histórico confiável.
define('PREDICTIVE_AMD_PROMEDIO_MINIMO', 45);
// --- Ritmo adaptativo (ociosidade vs fila de espera) ---
define('PREDICTIVE_AMD_IDLE_BOOST_SEC', 20);
define('PREDICTIVE_AMD_IDLE_AGGRESSIVE_SEC', 45);
define('PREDICTIVE_AMD_CONNECT_SLOW_SEC', 18);
define('PREDICTIVE_AMD_PIPELINE_WAIT_SLOW_SEC', 10);
define('PREDICTIVE_AMD_ANTICIPATION_RATIO_IDLE', 0.78);
define('PREDICTIVE_AMD_ANTICIPATION_RATIO_BOOST', 0.72);

class CampaignProcess extends TuberiaProcess
{
    private $DEBUG = FALSE; // VERDADERO si se activa la depuración

    private $_log;      // Log abierto por framework de demonio
    private $_dsn;      // Cadena que representa el DSN, estilo PDO
    private $_db;       // Conexión a la base de datos, PDO
    private $_ami = NULL;       // Conexión AMI a Asterisk
    private $_configDB; // Objeto de configuración desde la base de datos

    // Contadores para actividades ejecutadas regularmente
    private $_iTimestampUltimaRevisionCampanias = 0;    // Última revisión de campañas
    private $_iTimestampUltimaRevisionConfig = 0;       // Última revisión de configuración

    // Lista de campañas y colas que ya fueron avisadas a AMIEventProcess
    private $_campaniasAvisadas = array(
        'incoming'          =>  array(),
        'outgoing'          =>  array(),
        'incoming_id_queue' =>  array(),
    );

    // VERDADERO si existe tabla asterisk.trunks y se deben buscar troncales allí
    private $_existeTrunksFPBX = FALSE;

    /* Caché de información que fue leída para las troncales directas usadas en
     * marcación de campañas salientes desde la base de datos de FreePBX.
     */
    private $_plantillasMarcado;

    // Colunas opcionais de roteamento de saída (migração campaign_out)
    private $_campaignRoutingColumns = NULL;
    private $_asteriskVersion = array(1, 4, 0, 0);

    /* VERDADERO si al momento de verificar actividad en tubería, no habían
     * mensajes pendientes. Sólo cuando se esté ocioso se intentarán verificar
     * nuevas llamadas de la campaña. */
    private $_ociosoSinEventos = TRUE;

    /* Si se setea a VERDADERO, el programa intenta finalizar y no deben
     * colocarse nuevas llamadas.
     */
    private $_finalizandoPrograma = FALSE;

    public function inicioPostDemonio($infoConfig, &$oMainLog)
    {
    	$this->_log = $oMainLog;
        $this->_multiplex = new MultiplexServer(NULL, $this->_log);
        $this->_tuberia->registrarMultiplexHijo($this->_multiplex);
        $this->_tuberia->setLog($this->_log);

        // Interpretar la configuración del demonio
        $this->_dsn = $this->_interpretarConfiguracion($infoConfig);
        if (!$this->_iniciarConexionDB()) return FALSE;

        // Leer el resto de la configuración desde la base de datos
        try {
            $this->_configDB = new ConfigDB($this->_db, $this->_log);
        } catch (PDOException $e) {
            $this->_log->output("FATAL: no se puede leer configuración DB - ".$e->getMessage());
            return FALSE;
        }

        // Recuperarse de cualquier fin anormal anterior
        try {
            $this->_db->query('DELETE FROM current_calls WHERE 1');
            $this->_db->query('DELETE FROM current_call_entry WHERE 1');
            $this->_db->query("UPDATE call_entry SET status = 'fin-monitoreo' WHERE datetime_end IS NULL AND status <> 'fin-monitoreo'");
        } catch (PDOException $e) {
            $this->_log->output("FATAL: error al limpiar tablas current_calls - ".$e->getMessage());
        	return FALSE;
        }

        // Detectar capacidades de FreePBX y de call_center
        $this->_detectarTablaTrunksFPBX();

        // Iniciar la conexión Asterisk
        if (!$this->_iniciarConexionAMI()) return FALSE;

        // Registro de manejadores de eventos desde AMIEventProcess
        foreach (array('verificarFinLlamadasAgendables',) as $k)
            $this->_tuberia->registrarManejador('AMIEventProcess', $k, array($this, "msg_$k"));

        // Registro de manejadores de eventos desde HubProcess
        $this->_tuberia->registrarManejador('HubProcess', 'finalizando', array($this, "msg_finalizando"));

        $this->DEBUG = $this->_configDB->dialer_debug;
        return TRUE;
    }

    private function _interpretarConfiguracion($infoConfig)
    {
        $dbHost = 'localhost';
        $dbUser = 'asterisk';
        $dbPass = 'asterisk';
        if (isset($infoConfig['database']) && isset($infoConfig['database']['dbhost'])) {
            $dbHost = $infoConfig['database']['dbhost'];
            $this->_log->output('Usando host de base de datos: '.$dbHost);
        } else {
            $this->_log->output('Usando host (por omisión) de base de datos: '.$dbHost);
        }
        if (isset($infoConfig['database']) && isset($infoConfig['database']['dbuser']))
            $dbUser = $infoConfig['database']['dbuser'];
        if (isset($infoConfig['database']) && isset($infoConfig['database']['dbpass']))
            $dbPass = $infoConfig['database']['dbpass'];

        return array("mysql:host=$dbHost;dbname=call_center", $dbUser, $dbPass);
    }

    private function _iniciarConexionDB()
    {
    	try {
    		$this->_db = new PDO($this->_dsn[0], $this->_dsn[1], $this->_dsn[2]);
            $this->_db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->_db->setAttribute(PDO::ATTR_EMULATE_PREPARES, FALSE);
            return TRUE;
    	} catch (PDOException $e) {
            $this->_db = NULL;
            $this->_log->output("FATAL: no se puede conectar a DB - ".$e->getMessage());
    		return FALSE;
    	}
    }

    /**
     * Procedimiento que detecta la existencia de la tabla asterisk.trunks. Si
     * existe, la información de troncales está almacenada allí, y no en la
     * tabla globals. Esto se cumple en versiones recientes de FreePBX.
     *
     * @return void
     */
    private function _detectarTablaTrunksFPBX()
    {
        $dbConn = $this->_abrirConexionFreePBX();
        if (is_null($dbConn)) return;

        try {
        	$recordset = $dbConn->prepare("SHOW TABLES LIKE 'trunks'");
            $recordset->execute();
            $item = $recordset->fetch(PDO::FETCH_COLUMN, 0);
            $recordset->closeCursor();
            if ($item != 'trunks') {
                // Probablemente error de que asterisk.trunks no existe
            	$this->_log->output("INFO: tabla asterisk.trunks no existe, se asume FreePBX viejo.");
            } else {
                // asterisk.trunks existe
                $this->_log->output("INFO: tabla asterisk.trunks sí existe, se asume FreePBX reciente.");
                $this->_existeTrunksFPBX = TRUE;
            }
        } catch (PDOException $e) {
        	$this->_log->output("ERR: al consultar tabla de troncales: ".implode(' - ', $e->errorInfo));
        }
        $dbConn = NULL;
    }

    public function procedimientoDemonio()
    {
        // Verificar posible desconexión de la base de datos
        if (is_null($this->_db)) {
            $this->_log->output('INFO: intentando volver a abrir conexión a DB...');
            if (!$this->_iniciarConexionDB()) {
                $this->_log->output('ERR: no se puede restaurar conexión a DB, se espera...');
                usleep(5000000);
            } else {
                $this->_log->output('INFO: conexión a DB restaurada, se reinicia operación normal.');
                $this->_configDB->setDBConn($this->_db);
            }
        }

        // Verificar si la conexión AMI sigue siendo válida
        if (!is_null($this->_ami) && is_null($this->_ami->sKey)) $this->_ami = NULL;
        if (is_null($this->_ami) && !$this->_finalizandoPrograma) {
            if (!$this->_iniciarConexionAMI()) {
                $this->_log->output('ERR: no se puede restaurar conexión a Asterisk, se espera...');
                if (!is_null($this->_db)) {
                    if ($this->_multiplex->procesarPaquetes())
                        $this->_multiplex->procesarActividad(0);
                    else $this->_multiplex->procesarActividad(5);
                } else {
                    usleep(5000000);
                }
            } else {
                $this->_log->output('INFO: conexión a Asterisk restaurada, se reinicia operación normal.');

                /* TODO: si el Asterisk ha sido reiniciado, probablemente ha
                 * olvidado la totalidad de las llamadas en curso, así como los
                 * agentes que estaban logoneados. Es necesario implementar una
                 * verificación de si los agentes están logoneados, y resetear
                 * todo el estado del marcador si la información interna del
                 * marcador está desactualizada. */
            }
        }

        // Actualizar la generación de llamadas para las campañas
        if (!is_null($this->_db)) {
            try {
                if (!$this->_finalizandoPrograma) {
                    // Verificar si se ha cambiado la configuración
                    $this->_verificarCambioConfiguracion();

                    if ($this->_ociosoSinEventos) {
                        if (!is_null($this->_ami)) $this->_actualizarCampanias();
                    }
                }

                // Rutear todos los mensajes pendientes entre tareas
                $this->_ociosoSinEventos = !$this->_multiplex->procesarPaquetes();
                $this->_multiplex->procesarActividad($this->_ociosoSinEventos ? 1 : 0);
            } catch (PDOException $e) {
                $this->_log->output('ERR: '.__METHOD__.
                    ': no se puede realizar operación de base de datos: '.
                    implode(' - ', $e->errorInfo));
                $this->_log->output("ERR: traza de pila: \n".$e->getTraceAsString());
                if ($e->errorInfo[0] == 'HY000' && $e->errorInfo[1] == 2006) {
                    // Códigos correspondientes a pérdida de conexión de base de datos
                    $this->_log->output('WARN: '.__METHOD__.
                        ': conexión a DB parece ser inválida, se cierra...');
                    $this->_db = NULL;
                }
            }
        }

    	return TRUE;
    }

    public function limpiezaDemonio($signum)
    {
        // Mandar a cerrar todas las conexiones activas
        $this->_multiplex->finalizarServidor();

        // Desconectarse de la base de datos
        $this->_configDB = NULL;
    	if (!is_null($this->_db)) {
            $this->_log->output('INFO: desconectando de la base de datos...');
    		$this->_db = NULL;
    	}
    }

    private function _iniciarConexionAMI()
    {
        if (!is_null($this->_ami)) {
            $this->_log->output('INFO: Desconectando de sesión previa de Asterisk...');
            $this->_ami->disconnect();
            $this->_ami = NULL;
        }
        $astman = new AMIClientConn($this->_multiplex, $this->_log);

        $this->_log->output('INFO: Iniciando sesión de control de Asterisk...');
        if (!$astman->connect(
                $this->_configDB->asterisk_asthost,
                $this->_configDB->asterisk_astuser,
                $this->_configDB->asterisk_astpass)) {
            $this->_log->output("FATAL: no se puede conectar a Asterisk Manager");
            return FALSE;
        } else {
            // Averiguar la versión de Asterisk que se usa
            $this->_asteriskVersion = array(1, 4, 0, 0);
            $r = $astman->CoreSettings(); // Sólo disponible en Asterisk >= 1.6.0
            if ($r['Response'] == 'Success' && isset($r['AsteriskVersion'])) {
                $this->_asteriskVersion = explode('.', $r['AsteriskVersion']);
                $this->_log->output("INFO: CoreSettings reporta Asterisk ".implode('.', $this->_asteriskVersion));
            } else {
                $this->_log->output("INFO: no hay soporte CoreSettings en Asterisk Manager, se asume Asterisk 1.4.x.");
            }

            /* CampaignProcess no tiene manejadores de eventos AMI. Aunque el
             * objeto Predictor hace uso de eventos para recoger el resultado
             * de QueueStatus, tales eventos caen fuera del filtro manipulado
             * por Events(), y por lo tanto siempre se emiten.  */
            $astman->Events('off');

            $this->_ami = $astman;
            return TRUE;
        }
    }

    private function _verificarCambioConfiguracion()
    {
        $iTimestamp = time();
        if ($iTimestamp - $this->_iTimestampUltimaRevisionConfig > 3) {
            $this->_configDB->leerConfiguracionDesdeDB();
            $listaVarCambiadas = $this->_configDB->listaVarCambiadas();
            if (count($listaVarCambiadas) > 0) {
                if (in_array('dialer_debug', $listaVarCambiadas))
                    $this->DEBUG = $this->_configDB->dialer_debug;
                $this->_configDB->limpiarCambios();
            }
            $this->_iTimestampUltimaRevisionConfig = $iTimestamp;
        }
    }

    private function _actualizarCampanias()
    {
        // Revisar las campañas cada 3 segundos
        $iTimestamp = time();
        if ($iTimestamp - $this->_iTimestampUltimaRevisionCampanias >= INTERVALO_REVISION_CAMPANIAS) {

            /* Se actualiza timestamp de revisión aquí por si no se puede
             * actualizar más tarde debido a una excepción de DB. */
            $this->_iTimestampUltimaRevisionCampanias = $iTimestamp;

            $sFecha = date('Y-m-d', $iTimestamp);
            $sHora = date('H:i:s', $iTimestamp);
            $listaCampanias = array(
                'incoming'  =>  array(),
                'outgoing'  =>  array(),
            );

            // Desactivar todas las campañas que sigan activas y que hayan superado
            // la fecha final de duración de campaña
            $sPeticionDesactivarCaducas = <<<PETICION_DESACTIVAR_CADUCAS
UPDATE campaign SET estatus = "I" WHERE datetime_end < ? AND estatus = "A"
PETICION_DESACTIVAR_CADUCAS;
            $sth = $this->_db->prepare($sPeticionDesactivarCaducas);
            $sth->execute(array($sFecha));

            // Leer la lista de campañas salientes que entran en actividad ahora
            $sCamposRoteamento = $this->_sqlCamposRoteamentoCampania();
            $sPeticionCampanias = <<<PETICION_CAMPANIAS_SALIENTES
SELECT id, name, trunk, context, queue, max_canales, num_completadas,
    promedio, desviacion, retries, datetime_init, datetime_end, daytime_init,
    daytime_end, pause_if_no_available_agent, retry_after_seconds, predictive_amd
    {$sCamposRoteamento}
FROM campaign
WHERE datetime_init <= ? AND datetime_end >= ? AND estatus = "A"
    AND (
            (daytime_init < daytime_end AND daytime_init <= ? AND daytime_end >= ?)
        OR  (daytime_init > daytime_end AND (daytime_init <= ? OR daytime_end >= ?)
    )
)
PETICION_CAMPANIAS_SALIENTES;
            $recordset = $this->_db->prepare($sPeticionCampanias);
            $recordset->execute(array($sFecha, $sFecha, $sHora, $sHora, $sHora, $sHora));
            $recordset->setFetchMode(PDO::FETCH_ASSOC);
            foreach ($recordset as $tupla) {
            	$listaCampanias['outgoing'][] = $tupla;
            }

            // Desactivar todas las campañas que sigan activas y que hayan superado
            // la fecha final de duración de campaña
            $sPeticionDesactivarCaducas = <<<PETICION_DESACTIVAR_CADUCAS
UPDATE campaign_entry SET estatus = "I" WHERE datetime_end < ? AND estatus = "A"
PETICION_DESACTIVAR_CADUCAS;
            $sth = $this->_db->prepare($sPeticionDesactivarCaducas);
            $sth->execute(array($sFecha));

            // Leer la lista de campañas entrantes que entran en actividad ahora
            $sPeticionCampanias = <<<PETICION_CAMPANIAS_ENTRANTES
SELECT c.id, c.name, c.id_queue_call_entry, q.queue, c.datetime_init, c.datetime_end, c.daytime_init,
    c.daytime_end
FROM campaign_entry c, queue_call_entry q
WHERE q.id = c.id_queue_call_entry AND c.datetime_init <= ?
    AND c.datetime_end >= ? AND c.estatus = "A"
    AND (
            (c.daytime_init < c.daytime_end AND c.daytime_init <= ? AND c.daytime_end > ?)
        OR  (c.daytime_init > c.daytime_end AND (? < c.daytime_init OR c.daytime_end < ?)
    )
)
PETICION_CAMPANIAS_ENTRANTES;
            $recordset = $this->_db->prepare($sPeticionCampanias);
            $recordset->execute(array($sFecha, $sFecha, $sHora, $sHora, $sHora, $sHora));
            $recordset->setFetchMode(PDO::FETCH_ASSOC);
            foreach ($recordset as $tupla) {
                $listaCampanias['incoming'][] = $tupla;
            }

            // Construir lista de campañas y colas que no han sido todavía avisadas
            $listaCampaniasAvisar = array(
                'incoming'              =>  array(),    // Nuevas campañas entrantes
                'outgoing'              =>  array(),    // Nuevas campañas salientes
                'incoming_queue_new'    =>  array(),    // Nuevas colas definidas como entrantes
                'incoming_queue_old'    =>  array(),    // Colas que ya no están definidas como entrantes
            );
            foreach ($listaCampanias as $t => $l) {
                $listaIdx = array();
                foreach ($l as $tupla) {
                    $listaIdx[] = $tupla['id'];
                	if (!in_array($tupla['id'], $this->_campaniasAvisadas[$t])) {
                		$listaCampaniasAvisar[$t][$tupla['id']] = $tupla;
                	}
                }
                $this->_campaniasAvisadas[$t] = $listaIdx;
            }

            // Leer la lista de colas entrantes que pueden o no tener una campaña
            $listaColasActivas = array();
            $listaColasInactivas = array();
            foreach (
                $this->_db->query('SELECT id, queue, estatus FROM queue_call_entry')
                as $tupla) {
                if ($tupla['estatus'] == 'A') {
                    $listaColasActivas[$tupla['id']] = array(
                        'id'    =>  $tupla['id'],
                        'queue' =>  $tupla['queue'],
                    );
                } else {
                    $listaColasInactivas[$tupla['id']] = array(
                        'id'    =>  $tupla['id'],
                        'queue' =>  $tupla['queue'],
                    );
                }
            }
            $listaIdColas = array_keys($listaColasActivas);
            foreach (array_diff($listaIdColas, $this->_campaniasAvisadas['incoming_id_queue']) as $id)
                $listaCampaniasAvisar['incoming_queue_new'][$id] = $listaColasActivas[$id];
            foreach (array_diff($this->_campaniasAvisadas['incoming_id_queue'], $listaIdColas) as $id) {
                if (isset($listaColasInactivas[$id])) {
                    $listaCampaniasAvisar['incoming_queue_old'][$id] = $listaColasInactivas[$id];
                } else {
                    $this->_log->output("WARN: ".__METHOD__." no se encuentra queue_call_entry(id=$id)");
                }
            }
            if (count($listaCampaniasAvisar['incoming_queue_new']) != 0 ||
                count($listaCampaniasAvisar['incoming_queue_old']) != 0)
                $this->_campaniasAvisadas['incoming_id_queue'] = $listaIdColas;

            // Mandar a avisar a AMIEventProcess sobre las campañas y colas activas
            if (!(count($listaCampaniasAvisar['incoming']) == 0 &&
                count($listaCampaniasAvisar['outgoing']) == 0 &&
                count($listaCampaniasAvisar['incoming_queue_new']) == 0 &&
                count($listaCampaniasAvisar['incoming_queue_old']) == 0))
                $this->_tuberia->AMIEventProcess_nuevasCampanias($listaCampaniasAvisar);

            /* Se actualiza timestamp de revisión aquí por si no se puede
             * actualizar más tarde debido a una excepción de DB. */
            $this->_iTimestampUltimaRevisionCampanias = time();

            // Generar las llamadas para todas las campañas salientes activas
            foreach ($listaCampanias['outgoing'] as $tuplaCampania) {
                /* Se debe crear el predictor para cada campaña porque la
                 * generación de llamadas toma tiempo debido a las consultas a
                 * la base de datos, y para cuando pasa a la siguiente campaña
                 * que usa esa cola, la información podría estar obsoleta. */
                $oPredictor = new Predictor($this->_ami);
                $this->_actualizarLlamadasCampania($tuplaCampania, $oPredictor);

                /* Debido a las consultas a la base de datos realizadas para
                 * generar las llamadas a la campaña, es posible que se acumulen
                 * eventos pendientes de AMIEventProcess. Se despachan algunos
                 * eventos aquí para paliar la acumulación. */
                $this->_ociosoSinEventos = !$this->_multiplex->procesarPaquetes();
                $this->_multiplex->procesarActividad(0);

                /* Se actualiza timestamp de revisión aquí por si no se puede
                 * actualizar más tarde debido a una excepción de DB. */
                $this->_iTimestampUltimaRevisionCampanias = time();
            }
        }
    }

    private function _actualizarLlamadasCampania($infoCampania, $oPredictor)
    {
        // Limpiar estados atascados para que no bloqueen nuevas originaciones.
        $this->_liberarLlamadasAtascadas($infoCampania['id']);
        $this->_liberarTrunkZombiePosAtendimiento($infoCampania);

        if (!$this->_hayAgentesLogadosNaCola($infoCampania['queue'])) {
            $this->_finalizarChamadasAtivasSemAgente($infoCampania['id']);
            if ($this->DEBUG) {
                $this->_log->output("DEBUG: ".__METHOD__." (campania {$infoCampania['id']} ".
                    "cola {$infoCampania['queue']}) sem agente logado — discagem suspensa.");
            }
            return FALSE;
        }

        $iTimeoutOriginate = $this->_configDB->dialer_timeout_originate;
        if (is_null($iTimeoutOriginate) || $iTimeoutOriginate <= 0)
            $iTimeoutOriginate = NULL;
        else $iTimeoutOriginate *= 1000; // convertir a milisegundos

        // Construir plantillas de marcado para todos los troncos da campanha
        $listaTroncos = $this->_leerTroncosCampania($infoCampania);
        $sContextoSalida = $this->_resolverContextoSalida($infoCampania);
        $plantillasTrunk = $this->_construirPlantillasMarcadoCampania($listaTroncos, $sContextoSalida);
        if (is_null($plantillasTrunk)) {
            $this->_log->output("ERR: no se puede construir plantilla de marcado para los troncos de la campaña {$infoCampania['id']}!");
            $this->_log->output("ERR: Revise los mensajes previos. Si el problema es un tipo de trunk no manejado, ".
                "se requiere informar este tipo de trunk y/o actualizar su versión de CallCenter");
            return FALSE;
        }

        $bPredictiveAmd = (
            isset($infoCampania['predictive_amd']) &&
            (int)$infoCampania['predictive_amd'] === 1
        );
        $iPipelinePreAgente = $bPredictiveAmd
            ? $this->_contarLlamadasPipelinePreAgente($infoCampania['id'])
            : 0;
        $iLimitesPredictive = NULL;

        // Leer cuántas llamadas (como máximo) se pueden hacer por campaña
        if (!$bPredictiveAmd) {
            $iNumLlamadasColocar = $infoCampania['max_canales'];
            if (!is_null($iNumLlamadasColocar) && $iNumLlamadasColocar <= 0)
                $iNumLlamadasColocar = NULL;
            if (!is_null($iNumLlamadasColocar)) {
                $iLlamadasEnCurso = $this->_contarLlamadasEnCursoCampania($infoCampania['id']);
                $iNumLlamadasColocar -= $iLlamadasEnCurso;
                if ($iNumLlamadasColocar < 0) $iNumLlamadasColocar = 0;
                if ($this->DEBUG) {
                    $this->_log->output("DEBUG: ".__METHOD__." (campania {$infoCampania['id']} cola ".
                        "{$infoCampania['queue']}) max_canales={$infoCampania['max_canales']} ".
                        "llamadas_en_curso={$iLlamadasEnCurso} disponibles_por_canal={$iNumLlamadasColocar}");
                }
            }
        } else {
            $iNumLlamadasColocar = 0;
        }

        // Listar todas las llamadas agendables para la campaña
        $listaLlamadasAgendadas = $this->_actualizarLlamadasAgendables(
            $infoCampania, $listaTroncos, $plantillasTrunk, $sContextoSalida);

        // Averiguar cuantas llamadas se pueden hacer (por predicción), y tomar
        // el menor valor de entre máx campaña y predictivo.
        if ($this->DEBUG) {
            $this->_log->output('DEBUG: '.__METHOD__.' verificando agentes libres...');
        }

        // Parámetros requeridos para predicción de colocación de llamadas
        $infoCola = $this->_tuberia->AMIEventProcess_infoPrediccionCola($infoCampania['queue']);
        if (is_null($infoCola)) {
            if ($oPredictor->examinarColas(array($infoCampania['queue']))) {
                $infoCola = $oPredictor->infoPrediccionCola($infoCampania['queue']);
            }
        }

        if (is_null($infoCola)) {
            $this->_log->output('ERR: '.__METHOD__." no se puede obtener información de ".
                "estado de cola para (campania {$infoCampania['id']} ".
                "cola {$infoCampania['queue']}).");
            return FALSE;
        }

        $agentesOcupadosSegundos = (isset($infoCola['AGENTES_POR_DESOCUPAR']) && is_array($infoCola['AGENTES_POR_DESOCUPAR']))
            ? $infoCola['AGENTES_POR_DESOCUPAR']
            : array();
        $resumenPrediccion = ($this->_configDB->dialer_predictivo && ($infoCampania['num_completadas'] >= MIN_MUESTRAS))
            ? $oPredictor->predecirNumeroLlamadas($infoCola,
                $this->_configDB->dialer_qos,
                $infoCampania['promedio'],
                $this->_leerTiempoContestar($infoCampania['id']))
            : $oPredictor->predecirNumeroLlamadas($infoCola);
        $this->_corrigirPredicaoAgentesOcupados(
            $infoCampania,
            $resumenPrediccion,
            $agentesOcupadosSegundos);
        if ($this->DEBUG) {
            $this->_log->output('DEBUG: '.__METHOD__." (campania {$infoCampania['id']} ".
                "cola {$infoCampania['queue']}): resumen de predicción:\n".
                    "\tagentes libres.........: {$resumenPrediccion['AGENTES_LIBRES']}\n".
                    "\tagentes por desocuparse: {$resumenPrediccion['AGENTES_POR_DESOCUPAR']}\n".
                    "\tclientes en espera.....: {$resumenPrediccion['CLIENTES_ESPERA']}");
        }
        $bExigeAgenteLivre = (
            !$bPredictiveAmd &&
            isset($infoCampania['pause_if_no_available_agent']) &&
            (int)$infoCampania['pause_if_no_available_agent'] === 1
        );
        if ($bPredictiveAmd) {
            $iLimitesPredictive = $this->_resolverLimitesPredictiveAmd(
                $infoCampania,
                $listaTroncos,
                $resumenPrediccion,
                $agentesOcupadosSegundos,
                $iPipelinePreAgente);
            $iNumLlamadasColocar = $iLimitesPredictive['max_colocar'];
            $iMaxPredecidos = $iNumLlamadasColocar;
            if ($this->DEBUG) {
                $sMode = isset($iLimitesPredictive['mode']) ? $iLimitesPredictive['mode'] : 'unknown';
                $this->_log->output("DEBUG: ".__METHOD__." (campania {$infoCampania['id']} predictive_amd) ".
                    "mode={$sMode} boost=".($iLimitesPredictive['boost'] ? '1' : '0').
                    " ritmo=". (isset($iLimitesPredictive['ritmo']) ? $iLimitesPredictive['ritmo'] : 'n/a').
                    " idle_sec={$iLimitesPredictive['idle_sec']}".
                    " espera_fila=". (isset($iLimitesPredictive['clientes_espera']) ? $iLimitesPredictive['clientes_espera'] : 0).
                    " pipeline_wait=". (isset($iLimitesPredictive['pipeline_wait_sec']) ? $iLimitesPredictive['pipeline_wait_sec'] : 0).
                    " ant_ratio=". (isset($iLimitesPredictive['anticipation_ratio']) ? $iLimitesPredictive['anticipation_ratio'] : PREDICTIVE_AMD_ANTICIPATION_RATIO).
                    " tope={$iLimitesPredictive['tope']}".
                    " troncos={$iLimitesPredictive['linhas_tronco']}".
                    " pipeline={$iPipelinePreAgente}".
                    " max_colocar={$iNumLlamadasColocar}");
            }
        } elseif ($bExigeAgenteLivre) {
            // Só disca com agente realmente livre (sem predição sobre agente ocupado).
            $iMaxPredecidos = $resumenPrediccion['AGENTES_LIBRES'] - $resumenPrediccion['CLIENTES_ESPERA'];
        } else {
            $iMaxPredecidos = $resumenPrediccion['AGENTES_LIBRES'] + $resumenPrediccion['AGENTES_POR_DESOCUPAR'] - $resumenPrediccion['CLIENTES_ESPERA'];
        }

        if ($iMaxPredecidos < 0) $iMaxPredecidos = 0;
        if (!$bPredictiveAmd && (is_null($iNumLlamadasColocar) || $iNumLlamadasColocar > $iMaxPredecidos))
            $iNumLlamadasColocar = $iMaxPredecidos;


        // En Asterisk13 el Originate Response llega tarde, luego de que el llamado termina, no podemos considerar que está pendiente
        // Por ese motivo comentamos por ahora este bloque, para ver cual es el mejor curso de accion en el futuro y evitar
        // colocar llamados cuando hay algunos pendientes todavia.

        if ($iNumLlamadasColocar > 0) {

            // El valor de llamadas predichas no toma en cuenta las llamadas que han
            // sido generadas pero todavía no se recibe su OriginateResponse. Para
            // evitar sobrecolocar mientras las primeras llamadas esperan ser
            // contestadas, se cuentan tales llamadas y se resta. 

            $iNumEsperanRespuesta = count($listaLlamadasAgendadas) + $this->_contarLlamadasEsperandoRespuesta($infoCampania['queue']);
            if ($bPredictiveAmd) {
                // Pipeline em DB já reserva slot; evita bloqueio duplo por chamadas fantasma no AMI.
                $iNumEsperanRespuesta = max(0, $iNumEsperanRespuesta - $iPipelinePreAgente);
            }

            if ($iNumLlamadasColocar > $iNumEsperanRespuesta) {
                $iNumLlamadasColocar -= $iNumEsperanRespuesta;
            } else { 
                $iNumLlamadasColocar = 0;
            }
        }

        if (count($listaLlamadasAgendadas) <= 0 && $iNumLlamadasColocar <= 0) {
            if ($this->DEBUG) {
                $this->_log->output("DEBUG: ".__METHOD__." (campania {$infoCampania['id']} cola ".
                    "{$infoCampania['queue']}) no hay agentes libres ni a punto ".
                    "de desocuparse!");
            }
            return FALSE;
        }

        if ($this->DEBUG) {
            $this->_log->output("DEBUG: ".__METHOD__." (campania {$infoCampania['id']} cola ".
                "{$infoCampania['queue']}) se pueden colocar un máximo de ".
                "$iNumLlamadasColocar llamadas...");
        }

        if ($iNumLlamadasColocar > 0 && $this->_configDB->dialer_overcommit) {
            // Para compensar por falla de llamadas, se intenta colocar más de la cuenta. El porcentaje
            // de llamadas a sobre-colocar se determina a partir de la historia pasada de la campaña.
            $iVentanaHistoria = 60 * 30; // TODO: se puede autocalcular?
            $sPeticionASR =
                'SELECT COUNT(*) AS total, SUM(IF(status = "Failure" OR status = "NoAnswer", 0, 1)) AS exito ' .
                'FROM calls ' .
                'WHERE id_campaign = ? AND status IS NOT NULL ' .
                    'AND status <> "Placing" ' .
                    'AND fecha_llamada IS NOT NULL ' .
                    'AND fecha_llamada >= ?';
            $recordset = $this->_db->prepare($sPeticionASR);
            $recordset->execute(array($infoCampania['id'], date('Y-m-d H:i:s', time() - $iVentanaHistoria)));
            $tupla = $recordset->fetch(PDO::FETCH_ASSOC);
            $recordset->closeCursor();

            // Sólo considerar para más de 10 llamadas colocadas durante ventana
            if ($tupla['total'] >= 10 && $tupla['exito'] > 0) {
                $ASR = $tupla['exito'] / $tupla['total'];
                $ASR_safe = $ASR;
                if ($ASR_safe < 0.20) $ASR_safe = 0.20;
                $iNumLlamadasColocar = (int)round($iNumLlamadasColocar / $ASR_safe);
                if ($this->DEBUG) {
                    $this->_log->output(
                        "DEBUG: (campania {$infoCampania['id']} cola {$infoCampania['queue']}) ".
                        "en los últimos $iVentanaHistoria seg. tuvieron éxito " .
                        "{$tupla['exito']} de {$tupla['total']} llamadas colocadas (ASR=".(sprintf('%.2f', $ASR * 100))."%). Se colocan " .
                        "$iNumLlamadasColocar para compensar.");
                }
            }
        }


        // Leer tantas llamadas como fueron elegidas. Sólo se leen números con
        // status == NULL y bandera desactivada
        $listaLlamadas = $listaLlamadasAgendadas;
        $iNumTotalLlamadas = count($listaLlamadas);
        if ($iNumLlamadasColocar > 0) {
            $sFechaSys = date('Y-m-d');
            $sHoraSys = date('H:i:s');
            $iRetryAfter = isset($infoCampania['retry_after_seconds'])
                ? max(0, (int)$infoCampania['retry_after_seconds'])
                : 60;
            $sPeticionLlamadas = <<<PETICION_LLAMADAS
(SELECT 1 AS dummy_priority, id_campaign, id, phone, date_init AS dummy_date_init,
    time_init AS dummy_time_init, date_end AS dummy_date_end,
    time_end AS dummy_time_end, retries
FROM calls
WHERE id_campaign = ?
    AND (
        status IS NULL
        OR (
            status NOT IN ("Success", "Placing", "Ringing", "OnQueue", "OnHold", "Dialing")
            AND (
                ? = 0
                OR TIMESTAMPDIFF(SECOND,
                    COALESCE(end_time, start_time, fecha_llamada, datetime_originate, '1970-01-01 00:00:00'),
                    NOW()) >= ?
            )
        )
    )
    AND retries < ?
    AND dnc = 0
    AND (? BETWEEN date_init AND date_end AND ? BETWEEN time_init AND time_end)
    AND agent IS NULL)
UNION
(SELECT 2 AS dummy_priority, id_campaign, id, phone, date_init AS dummy_date_init,
    time_init AS dummy_time_init, date_end AS dummy_date_end,
    time_end AS dummy_time_end, retries
FROM calls
WHERE id_campaign = ?
    AND (
        status IS NULL
        OR (
            status NOT IN ("Success", "Placing", "Ringing", "OnQueue", "OnHold", "Dialing")
            AND (
                ? = 0
                OR TIMESTAMPDIFF(SECOND,
                    COALESCE(end_time, start_time, fecha_llamada, datetime_originate, '1970-01-01 00:00:00'),
                    NOW()) >= ?
            )
        )
    )
    AND retries < ?
    AND dnc = 0
    AND date_init IS NULL AND date_end IS NULL AND time_init IS NULL AND time_end IS NULL
    AND agent IS NULL)
ORDER BY dummy_priority, retries, dummy_date_end, dummy_time_end, dummy_date_init, dummy_time_init, id
LIMIT 0,?
PETICION_LLAMADAS;
            $recordset = $this->_db->prepare($sPeticionLlamadas);
            $recordset->execute(array(
                $infoCampania['id'],
                $iRetryAfter, $iRetryAfter,
                $infoCampania['retries'],
                $sFechaSys, $sHoraSys,
                $infoCampania['id'],
                $iRetryAfter, $iRetryAfter,
                $infoCampania['retries'],
                $iNumLlamadasColocar));
            $recordset->setFetchMode(PDO::FETCH_ASSOC);
            $pid = posix_getpid();
            $iMaxPorTronco = $this->_leerMaxChamadasPorTronco($infoCampania);
            $usoPorTronco = $this->_contarLlamadasActivasPorTronco($infoCampania['id']);
            $iSlotConcurrente = 0;
            foreach ($recordset as $tupla) {
                $iNumTotalLlamadas++;
                $sKey = sprintf('%d-%d-%d', $pid, $infoCampania['id'], $tupla['id']);
                $reintentoActual = is_null($tupla['retries']) ? 0 : (int)$tupla['retries'];
                $selTrunk = $this->_seleccionarTrunkParaLlamada(
                    $listaTroncos, $plantillasTrunk, $reintentoActual,
                    $usoPorTronco, $iMaxPorTronco, $iSlotConcurrente);
                if (is_null($selTrunk)) {
                    if ($this->DEBUG) {
                        $this->_log->output("DEBUG: ".__METHOD__." (campania {$infoCampania['id']}) ".
                            "sem capacidade de tronco para call {$tupla['id']} phone {$tupla['phone']}");
                    }
                    continue;
                }
                $sCanalTrunk = str_replace('$OUTNUM$', $tupla['phone'], $selTrunk['datos']['TRUNK']);
                $trunkKey = $this->_trunkKeyParaContagem($selTrunk['trunk']);
                if (!isset($usoPorTronco[$trunkKey])) $usoPorTronco[$trunkKey] = 0;
                $usoPorTronco[$trunkKey]++;
                $iSlotConcurrente++;

                /* Para poder monitorear el evento Onnewchannel, se depende de
                 * la cadena de marcado para identificar cuál de todos los eventos
                 * es el correcto. Si una llamada generada produce la misma cadena
                 * de marcado que una que ya se monitorea, o que otra en la misma
                 * lista, ocurrirán confusiones entre los eventos. Se filtran las
                 * llamadas que tengan cadenas de marcado repetidas. */
                if (!isset($listaLlamadas[$tupla['phone']])) {
                    // Llamada no repetida, se procesa normalmente
                    $tupla['actionid'] = $sKey;
                    $tupla['dialstring'] = $sCanalTrunk;
                    $tupla['trunk_selected'] = $selTrunk['trunk'];
                    $tupla['datos_trunk'] = $selTrunk['datos'];
                    $tupla['agent'] = NULL; // Marcar la llamada como no agendada
                	$listaLlamadas[$tupla['phone']] = $tupla;
                } else {
                	// Se ha encontrado en la lectura un número de teléfono repetido
                    $this->_log->output("INFO: se ignora llamada $sKey con DialString ".
                        "$sCanalTrunk - mismo DialString usado por llamada a punto de originar.");
                }
            }
        }

        if ($iNumTotalLlamadas <= 0) {
            /* Debido a que ahora las llamadas pueden agendarse a una hora
             * específica, puede ocurrir que la lista de llamadas por realizar
             * esté vacía porque hay llamadas agendadas, pero fuera del horario
             * indicado por la hora del sistema. Si la cuenta del query de abajo
             * devuelve al menos una llamada, se interrumpe el procesamiento y
             * se sale.
             */
            $sPeticionTotal =
                'SELECT COUNT(*) AS N FROM calls '.
                'WHERE id_campaign = ? '.
                    'AND (status IS NULL OR status NOT IN ("Success", "Placing", "Ringing", "OnQueue", "OnHold")) '.
                    'AND retries < ? '.
                    'AND dnc = 0';
            $recordset = $this->_db->prepare($sPeticionTotal);
            $recordset->execute(array($infoCampania['id'], $infoCampania['retries']));
            $iNumTotal = $recordset->fetch(PDO::FETCH_COLUMN, 0);
            $recordset->closeCursor();
            if (!is_null($iNumTotal) && $iNumTotal > 0) {
                if ($this->DEBUG) {
                    $this->_log->output("DEBUG: ".__METHOD__." (campania {$infoCampania['id']} ".
                        "cola {$infoCampania['queue']}) no hay llamadas a ".
                        "colocar; $iNumTotal llamadas agendadas pero fuera de ".
                        "horario.");
                }
                return FALSE;
            }
        }

        /* Verificar si las llamadas están colocadas en la lista de Do Not Call.
         * Esto puede ocurrir incluso si la bandera dnc es 0, si la lista se
         * actualiza luego de cargar la lista de llamadas salientes. */
        $recordset = $this->_db->prepare(
            'SELECT COUNT(*) FROM dont_call WHERE caller_id = ? AND status = "A"');
        $sth = $this->_db->prepare(
            'UPDATE calls SET dnc = 1 WHERE id_campaign = ? AND id = ?');
        foreach (array_keys($listaLlamadas) as $k) {
            $recordset->execute(array($k));
            $iNumDNC = $recordset->fetch(PDO::FETCH_COLUMN, 0);
            $recordset->closeCursor();
            if ($iNumDNC > 0) {
            	if ($this->DEBUG) {
            		$this->_log->output('DEBUG: '.__METHOD__." (campania {$infoCampania['id']} ".
                        "número $k encontrado en lista DNC, no se marcará.");
            	}
                $sth->execute(array($infoCampania['id'], $tupla['id']));
                unset($listaLlamadas[$k]);
            }
        }

        /* Mandar los teléfonos a punto de marcar a AMIEventProcess. Se espera
         * de vuelta una lista de los números que ya están repetidos y en proceso
         * de marcado. */
        if (count($listaLlamadas) > 0) {
            $listaKeyRepetidos = $this->_tuberia->AMIEventProcess_nuevasLlamadasMarcar($listaLlamadas);
            foreach ($listaKeyRepetidos as $k) {
            	$sKey = $listaLlamadas[$k]['actionid'];
                $sCanalTrunk = $listaLlamadas[$k]['dialstring'];
                $this->_log->output("INFO: se ignora llamada $sKey con DialString ".
                    "$sCanalTrunk - mismo DialString usado por llamada monitoreada.");
                unset($listaLlamadas[$k]);
            }
        }

        // Peticiones preparadas
        $sPeticionLlamadaColocada = <<<SQL_LLAMADA_COLOCADA
UPDATE calls SET status = 'Placing', datetime_originate = ?, fecha_llamada = NULL,
    datetime_entry_queue = NULL, start_time = NULL, end_time = NULL,
    duration_wait = NULL, duration = NULL, failure_cause = NULL,
    failure_cause_txt = NULL, uniqueid = NULL, id_agent = NULL,
    retries = retries + 1
WHERE id_campaign = ? AND id = ?
SQL_LLAMADA_COLOCADA;
        $sth_placing = $this->_db->prepare($sPeticionLlamadaColocada);

        // Generar realmente todas las llamadas leídas
        $queue_monitor_format = NULL;
        while (count($listaLlamadas) > 0) {
            $tupla = array_shift($listaLlamadas);

            $listaVars = array(
                'ID_CAMPAIGN'   =>  $infoCampania['id'],
                'ID_CALL'       =>  $tupla['id'],
                'NUMBER'        =>  $tupla['phone'],
                'QUEUE'         =>  $infoCampania['queue'],
                'CONTEXT'       =>  $infoCampania['context'],
            );
            if (!is_null($tupla['agent'])) {
                $listaVars['AGENTCHANNEL'] = $tupla['agent'];
                if (is_null($queue_monitor_format))
                    $queue_monitor_format = $this->_formatoGrabacionCola($infoCampania['queue']);
                $listaVars['QUEUE_MONITOR_FORMAT'] = $queue_monitor_format;
            }
            $sCadenaVar = $this->_construirCadenaVariables($listaVars);
            $reintentoActual = is_null($tupla['retries']) ? 0 : (int)$tupla['retries'];
            if (!isset($tupla['trunk_selected']) || !isset($tupla['datos_trunk'])) {
                $iMaxPorTronco = $this->_leerMaxChamadasPorTronco($infoCampania);
                $usoPorTronco = $this->_contarLlamadasActivasPorTronco($infoCampania['id']);
                $selTrunk = $this->_seleccionarTrunkParaLlamada(
                    $listaTroncos, $plantillasTrunk, $reintentoActual,
                    $usoPorTronco, $iMaxPorTronco, 0);
                if (is_null($selTrunk)) {
                    $this->_log->output("WARN: ".__METHOD__." campania {$infoCampania['id']} ".
                        "call {$tupla['id']} sem tronco disponivel — originacao ignorada.");
                    continue;
                }
                $tupla['trunk_selected'] = $selTrunk['trunk'];
                $tupla['datos_trunk'] = $selTrunk['datos'];
                $tupla['dialstring'] = str_replace(
                    '$OUTNUM$', $tupla['phone'], $selTrunk['datos']['TRUNK']);
            }
            $datosTrunkLlamada = $tupla['datos_trunk'];
            $trunkLlamada = $tupla['trunk_selected'];
            if ($this->DEBUG) {
                $this->_log->output("DEBUG: ".__METHOD__." generando llamada\n".
                    "\tClave....... {$tupla['actionid']}\n" .
                    "\tAgente...... ".(is_null($tupla['agent']) ? '(ninguno)' : $tupla['agent'])."\n" .
                    "\tDestino..... {$tupla['phone']}\n" .
                    "\tCola........ {$infoCampania['queue']}\n" .
                    "\tContexto.... {$infoCampania['context']}\n" .
                    "\tVar. Contexto $sCadenaVar\n" .
                    "\tReintento... $reintentoActual\n" .
                    "\tTrunk....... ".(is_null($trunkLlamada) ? '(por plan de marcado)' : $trunkLlamada)."\n" .
                    "\tPlantilla... ".$datosTrunkLlamada['TRUNK']."\n" .
                    "\tCaller ID... ".(isset($datosTrunkLlamada['CID']) ? $datosTrunkLlamada['CID'] : "(no definido)")."\n".
                    "\tCadena de marcado... {$tupla['dialstring']}\n".
                    "\tTimeout marcado..... ".(is_null($iTimeoutOriginate) ? '(por omisión)' : $iTimeoutOriginate.' ms.'));
            }

            /* La actualización de la llamada a estado Placing en la base de
             * datos debe realizarse ANTES de ejecutar el Originate, y también
             * debe de lanzarse el evento de progreso ANTES del originate. Se
             * confía en que AMIEventProcess lanzará el evento de Failure si el
             * Originate falla.
             *
             * La notificación de progreso de llamada se realiza a través de
             * AMIEventProcess para garantizar el orden de eventos y de escrituras
             * en la tabla call_progress_log.
             *
             * Si ocurre una excepción de base de datos aquí, se la deja
             * propagar luego de rollback. */
            try {
                $this->_db->beginTransaction();

                $iTimestampInicioOriginate = time();
                $sth_placing->execute(array(
                    date('Y-m-d H:i:s', $iTimestampInicioOriginate),
                    $infoCampania['id'],
                    $tupla['id']
                ));

                $this->_db->commit();
            } catch (PDOException $e) {
                if (!is_null($this->_db)) {
                    $this->_db->rollBack();
                }

                // Se deshace AMIEventProcess_nuevasLlamadasMarcar sin marcar
                $this->_log->output('WARN: '.__METHOD__.' abortando '.
                    count($listaLlamadas).' llamadas sin marcar debido a excepción de DB...');
                $llamadasAbortar = array($tupla['actionid']);
                foreach ($listaLlamadas as $t) $llamadasAbortar[] = $t['actionid'];
                $this->_tuberia->msg_AMIEventProcess_abortarNuevasLlamadasMarcar($llamadasAbortar);

                throw $e;
            }

            // Mandar a ejecutar la llamada a través de AMIEventProcess
            $this->_tuberia->AMIEventProcess_ejecutarOriginate(
                $tupla['actionid'], $iTimeoutOriginate, $iTimestampInicioOriginate,
                (is_null($tupla['agent']) ? $infoCampania['context'] : 'llamada_agendada'),
                (isset($datosTrunkLlamada['CID']) ? $datosTrunkLlamada['CID'] : $tupla['phone']),
                $sCadenaVar, $reintentoActual + 1,
                $trunkLlamada);
        }

        /* Só marca campanha como finalizada se não restam contatos pendentes
         * nem chamadas em estados transitórios (Placing, Ringing, etc.). */
        if ($iNumLlamadasColocar > 0 && $iNumTotalLlamadas <= 0) {
            $sthPendientes = $this->_db->prepare(
                'SELECT COUNT(*) FROM calls WHERE id_campaign = ? '.
                'AND dnc = 0 AND retries < ? '.
                'AND (status IS NULL OR status NOT IN ("Success", "Failure", "ShortCall", "NoAnswer", "Busy", "Congestion", "Hangup"))');
            $sthPendientes->execute(array($infoCampania['id'], $infoCampania['retries']));
            $iPendientes = (int)$sthPendientes->fetch(PDO::FETCH_COLUMN, 0);
            $sthPendientes->closeCursor();

            if ($iPendientes <= 0) {
                $this->_log->output('INFO: marcando campaña como finalizada: '.$infoCampania['id']);
                $sth = $this->_db->prepare('UPDATE campaign SET estatus = "T" WHERE id = ?');
                $sth->execute(array($infoCampania['id']));
            } elseif ($this->DEBUG) {
                $this->_log->output('DEBUG: '.__METHOD__." (campania {$infoCampania['id']}) ".
                    "no se marca como finalizada: $iPendientes llamadas pendientes o en curso.");
            }
        }
    }

    /* Leer el formato de grabación de la cola indicada por el parámetro, la cual
     * está indicada en queues_additional.conf */
    private function _formatoGrabacionCola($sCola)
    {
    	$sColaActual = NULL;
        foreach (file('/etc/asterisk/queues_additional.conf') as $s) {
    		$regs = NULL;
            if (preg_match('/^\[(\d+)\]/', $s, $regs)) {
    			$sColaActual = $regs[1];
    		} elseif ($sColaActual == $sCola && preg_match('/^monitor-format=(\w+)/', $s, $regs)) {
    			return $regs[1];
    		}
    	}
        return NULL;
    }

    private function _actualizarLlamadasAgendables($infoCampania, $listaTroncos, $plantillasTrunk, $sContextoSalida = 'from-internal')
    {
        $listaAgentesAgendados = $this->_listarAgentesAgendadosReserva($infoCampania['id']);
        if (count($listaAgentesAgendados) <= 0) return array();

        if ($this->DEBUG) {
            $this->_log->output('DEBUG: '.__METHOD__.': lista de agentes con llamadas agendadas: '.
                print_r($listaAgentesAgendados, 1));
        }
        $resultado = $this->_tuberia->AMIEventProcess_agentesAgendables($listaAgentesAgendados);
        if ($this->DEBUG) {
            $this->_log->output('DEBUG: '.__METHOD__.': resultado de agentesAgendables: '.
                print_r($resultado, 1));
        }

        // Leer una llamada para cada agente que se puede usar en agendamiento
        $listaLlamadas = array();
        $pid = posix_getpid();
        $iMaxPorTronco = $this->_leerMaxChamadasPorTronco($infoCampania);
        $usoPorTronco = $this->_contarLlamadasActivasPorTronco($infoCampania['id']);
        $iSlotConcurrente = 0;
        foreach ($resultado as $sAgente) {
            $tupla = $this->_listarLlamadasAgendables($infoCampania['id'], $sAgente);
            if (is_array($tupla)) {
                $tupla['actionid'] = sprintf('%d-%d-%d', $pid, $infoCampania['id'], $tupla['id']);
                $reintentoActual = is_null($tupla['retries']) ? 0 : (int)$tupla['retries'];
                $selTrunk = $this->_seleccionarTrunkParaLlamada(
                    $listaTroncos, $plantillasTrunk, $reintentoActual,
                    $usoPorTronco, $iMaxPorTronco, $iSlotConcurrente);
                if (is_null($selTrunk)) {
                    $this->_log->output('WARN: '.__METHOD__.': sem tronco disponivel para '.
                        'llamada agendada '.$tupla['id'].' agente '.$sAgente);
                    continue;
                }
                $tupla['dialstring'] = str_replace('$OUTNUM$', $tupla['phone'], $selTrunk['datos']['TRUNK']);
                $tupla['trunk_selected'] = $selTrunk['trunk'];
                $tupla['datos_trunk'] = $selTrunk['datos'];
                $trunkKey = $this->_trunkKeyParaContagem($selTrunk['trunk']);
                if (!isset($usoPorTronco[$trunkKey])) $usoPorTronco[$trunkKey] = 0;
                $usoPorTronco[$trunkKey]++;
                $iSlotConcurrente++;

                /* Para poder monitorear el evento Onnewchannel, se depende de la
                 * cadena de marcado para identificar cuál de todos los eventos es
                 * el correcto. Si una llamada generada produce la misma cadena de
                 * marcado que una que ya se monitorea, o que otra en la misma
                 * lista, ocurrirán confusiones entre los eventos. Se filtran las
                 * llamadas que tengan cadenas de marcado repetidas. */

                if (!isset($listaLlamadas[$tupla['phone']])) {
                    // Llamada no repetida, se procesa normalmente
                    $listaLlamadas[$tupla['phone']] = $tupla;
                } else {
                    // Se ha encontrado en la lectura un número de teléfono repetido
                    $this->_log->output("INFO: se ignora llamada {$tupla['actionid']} ".
                        "con DialString {$tupla['dialstring']} - mismo DialString ".
                        "usado por llamada a punto de originar.");
                }
            } else {
                $this->_log->output('WARN: '.__METHOD__.': no se encontró '.
                    'llamada agendada esperada para agente: '.$sAgente);
            }
        }

        return $listaLlamadas;
    }

    /**
     * Procedimiento para obtener el número de segundos de reserva de una campaña
     */
    private function _getSegundosReserva($idCampaign)
    {
        return 30;  // TODO: volver configurable en DB o por campaña
    }

    /**
     * Función para listar todos los agentes que tengan al menos una llamada
     * agendada, ahora, o en los siguientes RESERVA segundos, donde RESERVA se
     * reporta por getSegundosReserva().
     *
     * @return array    Lista de agentes
     */
    private function _listarAgentesAgendadosReserva($id_campania)
    {
        $listaAgentes = array();
        $iSegReserva = $this->_getSegundosReserva($id_campania);
        $sFechaSys = date('Y-m-d');
        $iTimestamp = time();
        $sHoraInicio = date('H:i:s', $iTimestamp);
        $sHoraFinal = date('H:i:s', $iTimestamp + $iSegReserva);

        // Listar todos los agentes que tienen alguna llamada agendada dentro del horario
        $sPeticionAgentesAgendados = <<<PETICION_AGENTES_AGENDADOS
SELECT DISTINCT agent FROM calls, campaign
WHERE calls.id_campaign = ?
    AND (calls.status IS NULL OR calls.status NOT IN ("Success", "Placing", "Ringing", "OnQueue", "OnHold"))
    AND calls.dnc = 0
    AND calls.date_init <= ? AND calls.date_end >= ? AND calls.time_init <= ? AND calls.time_end >= ?
    AND calls.retries < campaign.retries
    AND calls.id_campaign = campaign.id
    AND calls.agent IS NOT NULL
PETICION_AGENTES_AGENDADOS;
        $recordset = $this->_db->prepare($sPeticionAgentesAgendados);
        $recordset->execute(array(
            $id_campania,
            $sFechaSys,
            $sFechaSys,
            $sHoraFinal,
            $sHoraInicio));
        $listaAgentes = $recordset->fetchAll(PDO::FETCH_COLUMN, 0);
        return $listaAgentes;
    }

    /**
     * Función para contar todas las llamadas agendadas para el agente indicado,
     * clasificadas en llamadas agendables AHORA, y llamadas que caen en RESERVA.
     *
     * @return array Tupla de la forma array(AHORA => x, RESERVA => y)
     */
    private function _contarLlamadasAgendablesReserva($id_campania, $sAgent)
    {
        $cuentaLlamadas = array('AHORA' => 0, 'RESERVA' => 0);
        $iSegReserva = $this->_getSegundosReserva($id_campania);
        $sFechaSys = date('Y-m-d');
        $iTimestamp = time();
        $sHoraInicio = date('H:i:s', $iTimestamp);
        $sHoraFinal = date('H:i:s', $iTimestamp + $iSegReserva);

    $sPeticionLlamadasAgente = <<<PETICION_LLAMADAS_AGENTE
SELECT COUNT(*) AS TOTAL, SUM(IF(calls.time_init > ?, 1, 0)) AS RESERVA
FROM calls, campaign
WHERE calls.id_campaign = ?
    AND calls.agent = ?
    AND (calls.status IS NULL OR calls.status NOT IN ("Success", "Placing", "Ringing", "OnQueue", "OnHold"))
    AND calls.dnc = 0
    AND calls.date_init <= ? AND calls.date_end >= ? AND calls.time_init <= ? AND calls.time_end >= ?
    AND calls.retries < campaign.retries
    AND calls.id_campaign = campaign.id
PETICION_LLAMADAS_AGENTE;
        $recordset = $this->_db->prepare($sPeticionLlamadasAgente);
        $recordset->execute(array(
                $sHoraInicio,
                $id_campania,
                $sAgent,
                $sFechaSys,
                $sFechaSys,
                $sHoraFinal,
                $sHoraInicio));
        $tupla = $recordset->fetch(PDO::FETCH_NUM);
        $recordset->closeCursor();
        $cuentaLlamadas['RESERVA'] = $tupla[1];
        $cuentaLlamadas['AHORA'] = $tupla[0] - $cuentaLlamadas['RESERVA'];
        return $cuentaLlamadas;
    }

    /**
     * Procedimiento para listar la primera llamada agendable para la campaña y el
     * agente indicados.
     */
    private function _listarLlamadasAgendables($id_campania, $sAgente)
    {
        $sFechaSys = date('Y-m-d');
        $sHoraSys = date('H:i:s');

        $sPeticionLlamadasAgente = <<<PETICION_LLAMADAS_AGENTE
SELECT calls.id_campaign, calls.id, calls.phone, calls.agent, calls.retries
FROM calls, campaign
WHERE calls.id_campaign = ?
    AND calls.agent = ?
    AND (calls.status IS NULL OR calls.status NOT IN ("Success", "Placing", "Ringing", "OnQueue", "OnHold"))
    AND calls.dnc = 0
    AND calls.date_init <= ? AND calls.date_end >= ? AND calls.time_init <= ? AND calls.time_end >= ?
    AND calls.retries < campaign.retries
    AND calls.id_campaign = campaign.id
ORDER BY calls.retries, calls.date_end, calls.time_end, calls.date_init, calls.time_init
LIMIT 0,1
PETICION_LLAMADAS_AGENTE;
        $recordset = $this->_db->prepare($sPeticionLlamadasAgente);
        $recordset->execute(array(
            $id_campania,
            $sAgente,
            $sFechaSys,
            $sFechaSys,
            $sHoraSys,
            $sHoraSys));
        $tupla = $recordset->fetch(PDO::FETCH_ASSOC);
        $recordset->closeCursor();
        return $tupla;
    }

    private function _usaRoteamentoClasseServico($infoCampania)
    {
        return isset($infoCampania['outbound_context'])
            && !is_null($infoCampania['outbound_context'])
            && trim($infoCampania['outbound_context']) !== ''
            && preg_match('/^[a-zA-Z0-9_-]+$/', trim($infoCampania['outbound_context']));
    }

    private function _leerTroncosCampania($infoCampania)
    {
        if ($this->_usaRoteamentoClasseServico($infoCampania)) {
            $this->_log->output("INFO: ".__METHOD__." campania {$infoCampania['id']} ".
                "COS={$infoCampania['outbound_context']} — discagem via dialplan ".
                "(rotas/prefixos da classe; troncos da campanha ignorados).");
            return array(NULL);
        }

        $idCampania = $infoCampania['id'];
        $trunkLegacy = isset($infoCampania['trunk']) ? $infoCampania['trunk'] : NULL;

        try {
            $sth = $this->_db->prepare(
                'SELECT trunk FROM campaign_trunk WHERE id_campaign = ? ORDER BY orden ASC');
            $sth->execute(array($idCampania));
            $troncos = $sth->fetchAll(PDO::FETCH_COLUMN, 0);
            $sth->closeCursor();
            if (is_array($troncos) && count($troncos) > 0) {
                return $troncos;
            }
        } catch (PDOException $e) {
            // Tabela campaign_trunk pode não existir em instalações antigas
        }

        if (is_null($trunkLegacy) || $trunkLegacy === '') {
            return array(NULL);
        }
        return array($trunkLegacy);
    }

    private function _construirPlantillasMarcadoCampania($listaTroncos, $sContextoSalida = 'from-internal')
    {
        $plantillas = array();
        foreach ($listaTroncos as $sTrunk) {
            $key = is_null($sTrunk) ? '' : $sTrunk;
            $plantillas[$key] = $this->_construirPlantillaMarcado($sTrunk, $sContextoSalida);
            if (is_null($plantillas[$key])) return NULL;
        }
        return $plantillas;
    }

    private function _seleccionarTrunkPorReintento($listaTroncos, $plantillas, $reintento)
    {
        $n = count($listaTroncos);
        if ($n <= 0) {
            return array(
                'trunk' =>  NULL,
                'datos' =>  $this->_construirPlantillaMarcado(NULL),
            );
        }
        $idx = ((int)$reintento) % $n;
        $sTrunk = $listaTroncos[$idx];
        $key = is_null($sTrunk) ? '' : $sTrunk;
        return array(
            'trunk' =>  $sTrunk,
            'datos' =>  $plantillas[$key],
        );
    }

    /**
     * Escolhe tronco respeitando rotação por tentativa, balanceamento concorrente
     * e limite max_calls_per_trunk da campanha.
     */
    private function _seleccionarTrunkParaLlamada(
        $listaTroncos, $plantillas, $reintento, &$usoPorTronco, $iMaxPorTronco, $iSlotConcurrente = 0)
    {
        $n = count($listaTroncos);
        if ($n <= 0) {
            return $this->_seleccionarTrunkPorReintento($listaTroncos, $plantillas, $reintento);
        }

        $startIdx = (((int)$reintento) + (int)$iSlotConcurrente) % $n;
        for ($i = 0; $i < $n; $i++) {
            $idx = ($startIdx + $i) % $n;
            $sTrunk = $listaTroncos[$idx];
            $trunkKey = $this->_trunkKeyParaContagem($sTrunk);
            $enUso = isset($usoPorTronco[$trunkKey]) ? (int)$usoPorTronco[$trunkKey] : 0;
            if ($enUso < $iMaxPorTronco) {
                $key = is_null($sTrunk) ? '' : $sTrunk;
                return array(
                    'trunk' =>  $sTrunk,
                    'datos' =>  $plantillas[$key],
                );
            }
        }
        return NULL;
    }

    private function _trunkKeyParaContagem($sTrunk)
    {
        if (is_null($sTrunk) || trim((string)$sTrunk) === '') {
            return '__dialplan__';
        }
        return (string)$sTrunk;
    }

    private function _resolverContextoSalida($infoCampania)
    {
        if (isset($infoCampania['outbound_context'])
            && !is_null($infoCampania['outbound_context'])
            && trim($infoCampania['outbound_context']) !== '') {
            $ctx = trim($infoCampania['outbound_context']);
            if (preg_match('/^[a-zA-Z0-9_-]+$/', $ctx)) {
                return $ctx;
            }
        }
        return 'from-internal';
    }

    private function _detectarColumnasRoteamentoCampania()
    {
        if (!is_null($this->_campaignRoutingColumns)) {
            return $this->_campaignRoutingColumns;
        }
        $this->_campaignRoutingColumns = FALSE;
        if (is_null($this->_db)) {
            return FALSE;
        }
        try {
            $recordset = $this->_db->prepare("SHOW COLUMNS FROM campaign LIKE 'outbound_context'");
            $recordset->execute();
            $item = $recordset->fetch(PDO::FETCH_COLUMN, 0);
            $recordset->closeCursor();
            $this->_campaignRoutingColumns = ($item === 'outbound_context');
        } catch (PDOException $e) {
            $this->_log->output('WARN: '.__METHOD__.' - '.$e->getMessage());
        }
        return $this->_campaignRoutingColumns;
    }

    private function _sqlCamposRoteamentoCampania()
    {
        return $this->_detectarColumnasRoteamentoCampania()
            ? ', outbound_context, max_calls_per_trunk'
            : '';
    }

    private function _leerMaxChamadasPorTronco($infoCampania)
    {
        $n = isset($infoCampania['max_calls_per_trunk'])
            ? (int)$infoCampania['max_calls_per_trunk']
            : 1;
        if ($n < 1) $n = 1;
        if ($n > 50) $n = 50;
        return $n;
    }

    private function _contarLlamadasActivasPorTronco($idCampaign)
    {
        // Só conta chamada viva (sem end_time). Placing com end_time é fantasma.
        $sPeticionSQL = <<<SQL_TRUNK_USAGE
SELECT trunk, COUNT(*) AS N
FROM calls
WHERE id_campaign = ?
    AND end_time IS NULL
    AND status IN ("Placing", "Dialing", "Ringing", "OnQueue", "OnHold", "Success")
GROUP BY trunk
SQL_TRUNK_USAGE;
        $recordset = $this->_db->prepare($sPeticionSQL);
        $recordset->execute(array($idCampaign));
        $uso = array();
        foreach ($recordset->fetchAll(PDO::FETCH_ASSOC) as $tupla) {
            $trunkKey = $this->_trunkKeyParaContagem(
                isset($tupla['trunk']) ? $tupla['trunk'] : NULL);
            $uso[$trunkKey] = isset($tupla['N']) ? (int)$tupla['N'] : 0;
        }
        $recordset->closeCursor();
        return $uso;
    }

    /**
     * Procedimiento que construye una plantilla de marcado a partir de una
     * definición de trunk. Una plantilla de marcado es una cadena de texto de
     * la forma 'blablabla$OUTNUM$blabla' donde $OUTNUM$ es el lugar en que
     * debe constar el número saliente que va a marcarse. Por ejemplo, para
     * trunks de canales ZAP, la plantilla debe ser algo como Zap/g0/$OUTNUM$
     *
     * @param   string  $sTrunk     Patrón que define el trunk a usar por la campaña
     *
     * @return  mixed   La cadena de plantilla de marcado, o NULL en error
     */
    private function _construirPlantillaMarcado($sTrunk, $sContextoSalida = 'from-internal')
    {
        if (is_null($sTrunk)) {
            $ctx = trim($sContextoSalida);
            if ($ctx === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $ctx)) {
                $ctx = 'from-internal';
            }
            return array('TRUNK' => 'Local/$OUTNUM$@'.$ctx);
        } elseif (stripos($sTrunk, '$OUTNUM$') !== FALSE) {
            // Este es un trunk personalizado que provee $OUTNUM$ ya preparado
            return array('TRUNK' => $sTrunk);
        } elseif (strpos($sTrunk, 'SIP/') === 0
            || stripos($sTrunk, 'Zap/') === 0
            || stripos($sTrunk, 'DAHDI/') === 0
            || strpos($sTrunk,  'IAX/') === 0
            || strpos($sTrunk, 'IAX2/') === 0) {
            // Este es un trunk Zap o SIP. Se debe concatenar el prefijo de marcado
            // (si existe), y a continuación el número a marcar.
            $infoTrunk = $this->_leerPropiedadesTrunk($sTrunk);
            if (is_null($infoTrunk)) return NULL;

            // SIP/TRUNKLABEL/<PREFIX>$OUTNUM$
            $sPlantilla = $sTrunk.'/';
            if (isset($infoTrunk['PREFIX'])) $sPlantilla .= $infoTrunk['PREFIX'];
            $sPlantilla .= '$OUTNUM$';

            // Agregar información de Caller ID, si está disponible
            $plantilla = array('TRUNK' => $sPlantilla);
            if (isset($infoTrunk['CID']) && trim($infoTrunk['CID']) != '')
                $plantilla['CID'] = $infoTrunk['CID'];
            return $plantilla;
        } else {
            $this->_log->output("ERR: trunk '$sTrunk' es un tipo de trunk desconocido. Actualice su versión de CallCenter.");
            return NULL;
        }
    }

    /**
     * Procedimiento que lee las propiedades del trunk indicado a partir de la
     * base de datos de FreePBX. Este procedimiento puede tomar algo de tiempo,
     * porque se requiere la información de /etc/amportal.conf para obtener las
     * credenciales para conectarse a la base de datos.
     *
     * @param   string  $sTrunk     Trunk sobre la cual leer información de DB
     *
     * @return  mixed   NULL en caso de error, o arreglo de propiedades
     */
    private function _leerPropiedadesTrunk($sTrunk)
    {
        /* Para evitar excesivas conexiones, se mantiene un cache de la información leída
         * acerca de un trunk durante los últimos 30 segundos.
         */
        if (isset($this->_plantillasMarcado[$sTrunk])) {
            if (time() - $this->_plantillasMarcado[$sTrunk]['TIMESTAMP'] >= 30)
                unset($this->_plantillasMarcado[$sTrunk]);
        }
        if (isset($this->_plantillasMarcado[$sTrunk])) {
            return $this->_plantillasMarcado[$sTrunk]['PROPIEDADES'];
        }

        $dbConn = $this->_abrirConexionFreePBX();
        if (is_null($dbConn)) return NULL;

        $infoTrunk = NULL;
        $sTrunkConsulta = $sTrunk;

        try {
            if ($this->_existeTrunksFPBX) {
                /* Consulta directa de las opciones del trunk indicado. Se debe
                 * separar la tecnología del nombre de la troncal, y consultar en
                 * campos separados en la tabla asterisk.trunks */
                $camposTrunk = explode('/', $sTrunkConsulta, 2);
                if (count($camposTrunk) < 2) {
                    $this->_log->output("ERR: trunk '$sTrunkConsulta' no se puede interpretar, se espera formato TECH/CHANNELID");
                    $dbConn = NULL;
                    return NULL;
                }

                // Formas posibles de localizar la información deseada de troncales
                $listaIntentos = array(
                    array(
                        'tech'      => strtolower($camposTrunk[0]),
                        'channelid' => $camposTrunk[1]
                    ),
                );
                if ($listaIntentos[0]['tech'] == 'dahdi') {
                    $listaIntentos[] = array(
                        'tech'      => 'zap',
                        'channelid' => $camposTrunk[1]
                    );
                }
                $sPeticionSQL =
                    'SELECT outcid AS CID, dialoutprefix AS PREFIX '.
                    'FROM trunks WHERE tech = ? AND channelid = ?';
                $recordset = $dbConn->prepare($sPeticionSQL);
                foreach ($listaIntentos as $tuplaIntento) {
                    $recordset->execute(array($tuplaIntento['tech'], $tuplaIntento['channelid']));
                    $tupla = $recordset->fetch(PDO::FETCH_ASSOC);
                    $recordset->closeCursor();
                    if ($tupla) {
                        $infoTrunk = array();
                        if ($tupla['CID'] != '') $infoTrunk['CID'] = $tupla['CID'];
                        if ($tupla['PREFIX'] != '') $infoTrunk['PREFIX'] = $tupla['PREFIX'];
                        $this->_plantillasMarcado[$sTrunk] = array(
                            'TIMESTAMP'     =>  time(),
                            'PROPIEDADES'   =>  $infoTrunk,
                        );
                        break;
                    }
                }
            } else {
                /* Buscar cuál de las opciones describe el trunk indicado. En FreePBX,
                 * la información de los trunks está guardada en la tabla 'globals',
                 * donde globals.value tiene el nombre del trunk buscado, y
                 * globals.variable es de la forma OUT_NNNNN. El valor de NNN se usa
                 * para consultar el resto de las variables
                 */
                $recordset = $dbConn->prepare("SELECT variable FROM globals WHERE value = ? AND variable LIKE 'OUT_%'");
                $recordset->execute(array($sTrunkConsulta));
                $sVariable = $recordset->fetch(PDO::FETCH_COLUMN, 0);
                $recordset->closeCursor();
                if (!$sVariable && strpos($sTrunkConsulta, 'DAHDI') !== 0) {
                    $this->_log->output("ERR: al consultar información de trunk '$sTrunkConsulta' en FreePBX (1) - trunk no se encuentra!");
                    $dbConn = NULL;
                    return NULL;
                }

                if (!$sVariable && strpos($sTrunkConsulta, 'DAHDI') === 0) {
                    /* Podría ocurrir que esta versión de FreePBX todavía guarda la
                     * información sobre troncales DAHDI bajo nombres ZAP. Para
                     * encontrarla, se requiere de transformación antes de la consulta.
                     */
                    $sTrunkConsulta = str_replace('DAHDI', 'ZAP', $sTrunk);
                    $recordset->execute(array($sTrunkConsulta));
                    $sVariable = $recordset->fetch(PDO::FETCH_COLUMN, 0);
                    $recordset->closeCursor();
                    if (!$sVariable) {
                        $this->_log->output("ERR: al consultar información de trunk '$sTrunkConsulta' en FreePBX (1) - trunk no se encuentra!");
                        $dbConn = NULL;
                        return NULL;
                    }
                }

                $regs = NULL;
                if (!preg_match('/^OUT_([[:digit:]]+)$/', $sVariable, $regs)) {
                    $this->_log->output("ERR: al consultar información de trunk '$sTrunkConsulta' en FreePBX (1) - se esperaba OUT_NNN pero se encuentra $sVariable - versión incompatible de FreePBX?");
                } else {
                    $iNumTrunk = $regs[1];

                    // Consultar todas las variables asociadas al trunk
                    $sPeticionSQL = 'SELECT variable, value FROM globals WHERE variable LIKE ?';
                    $recordset = $dbConn->prepare($sPeticionSQL);
                    $recordset->execute(array('OUT%_'.$iNumTrunk));
                    $recordset->setFetchMode(PDO::FETCH_ASSOC);
                    $infoTrunk = array();
                    $sRegExp = '/^OUT(.+)_'.$iNumTrunk.'$/';
                    foreach ($recordset as $tupla) {
                        $regs = NULL;
                        if (preg_match($sRegExp, $tupla['variable'], $regs)) {
                            $sValor = trim($tupla['value']);
                            if ($sValor != '') $infoTrunk[$regs[1]] = $sValor;
                        }
                    }
                    $this->_plantillasMarcado[$sTrunk] = array(
                        'TIMESTAMP'     =>  time(),
                        'PROPIEDADES'   =>  $infoTrunk,
                    );
                }
            }
        } catch (PDOException $e) {
        	$this->_log->output(
                "ERR: al consultar información de trunk '$sTrunkConsulta' en FreePBX - ".
                implode(' - ', $e->errorInfo));
        }

        $dbConn = NULL;
        return $infoTrunk;
    }

    // TODO: encontrar manera elegante de tener una sola definición
    private function _abrirConexionFreePBX()
    {
        $sNombreConfig = '/etc/amportal.conf';  // TODO: vale la pena poner esto en config?

        // De algunas pruebas se desprende que parse_ini_file no puede parsear
        // /etc/amportal.conf, de forma que se debe abrir directamente.
        $dbParams = array();
        $hConfig = fopen($sNombreConfig, 'r');
        if (!$hConfig) {
            $this->_log->output('ERR: no se puede abrir archivo '.$sNombreConfig.' para lectura de parámetros FreePBX.');
            return NULL;
        }
        while (!feof($hConfig)) {
            $sLinea = fgets($hConfig);
            if ($sLinea === FALSE) break;
            $sLinea = trim($sLinea);
            if ($sLinea == '') continue;
            if ($sLinea[0] == '#') continue;

            $regs = NULL;
            if (preg_match('/^([[:alpha:]]+)[[:space:]]*=[[:space:]]*(.*)$/', $sLinea, $regs)) switch ($regs[1]) {
            case 'AMPDBHOST':
            case 'AMPDBUSER':
            case 'AMPDBENGINE':
            case 'AMPDBPASS':
                $dbParams[$regs[1]] = $regs[2];
                break;
            }
        }
        fclose($hConfig); unset($hConfig);

        // Abrir la conexión a la base de datos, si se tienen todos los parámetros
        if (count($dbParams) < 4) {
            $this->_log->output('ERR: archivo '.$sNombreConfig.
                ' de parámetros FreePBX no tiene todos los parámetros requeridos para conexión.');
            return NULL;
        }
        if ($dbParams['AMPDBENGINE'] != 'mysql' && $dbParams['AMPDBENGINE'] != 'mysqli') {
            $this->_log->output('ERR: archivo '.$sNombreConfig.
                ' de parámetros FreePBX especifica AMPDBENGINE='.$dbParams['AMPDBENGINE'].
                ' que no ha sido probado.');
            return NULL;
        }
        try {
            $dbConn = new PDO("mysql:host={$dbParams['AMPDBHOST']};dbname=asterisk",
                $dbParams['AMPDBUSER'], $dbParams['AMPDBPASS']);
            $dbConn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $dbConn->setAttribute(PDO::ATTR_EMULATE_PREPARES, FALSE);
            return $dbConn;
        } catch (PDOException $e) {
            $this->_log->output("ERR: no se puede conectar a DB de FreePBX - ".
                $e->getMessage());
            return NULL;
        }
    }

    private function _leerTiempoContestar($idCampaign)
    {
    	return $this->_tuberia->AMIEventProcess_leerTiempoContestar($idCampaign);
    }

    /* Contar el número de llamadas que se colocaron en la cola $queue y que han
     * sido originadas, pero todavía esperan respuesta */
    private function _contarLlamadasEsperandoRespuesta($queue)
    {
        return $this->_tuberia->AMIEventProcess_contarLlamadasEsperandoRespuesta($queue);
    }

    private function _hayAgentesLogadosNaCola($sQueue)
    {
        $iCount = $this->_tuberia->AMIEventProcess_contarAgentesLogadosCola($sQueue);
        return is_numeric($iCount) && (int)$iCount > 0;
    }

    /**
     * Fecha chamadas órfãs quando nenhum agente está logado na fila da campanha.
     * Evita antecipação AMD disparar discagem com Success fantasma no banco.
     */
    private function _finalizarChamadasAtivasSemAgente($idCampaign)
    {
        $sPeticionSQL = <<<SQL_ORFAS_SEM_AGENTE
SELECT c.id, c.status, c.phone
FROM calls c
WHERE c.id_campaign = ?
    AND c.end_time IS NULL
    AND c.status IN ('Success', 'OnHold', 'Placing', 'Dialing', 'Ringing', 'OnQueue')
SQL_ORFAS_SEM_AGENTE;
        $sthList = $this->_db->prepare($sPeticionSQL);
        $sthList->execute(array($idCampaign));
        $filas = $sthList->fetchAll(PDO::FETCH_ASSOC);
        $sthList->closeCursor();

        if (count($filas) <= 0) {
            return;
        }

        $sPeticionSQL = <<<SQL_FECHAR_ORFA
UPDATE calls
SET
    status = 'Failure',
    end_time = IFNULL(end_time, NOW()),
    failure_cause_txt = COALESCE(failure_cause_txt, 'No agent logged in')
WHERE id_campaign = ? AND id = ?
    AND end_time IS NULL
    AND status IN ('Success', 'OnHold', 'Placing', 'Dialing', 'Ringing', 'OnQueue')
SQL_FECHAR_ORFA;
        $sth = $this->_db->prepare($sPeticionSQL);

        $sPeticionSQLCC = 'DELETE FROM current_calls WHERE id_call = ?';
        $sthCC = $this->_db->prepare($sPeticionSQLCC);

        foreach ($filas as $fila) {
            $idCall = (int)$fila['id'];
            $sPhone = isset($fila['phone']) ? (string)$fila['phone'] : '';
            $sth->execute(array($idCampaign, $idCall));
            $sthCC->execute(array($idCall));
            $this->_colgarCanaisDiscagemPorTelefone($sPhone);
            $this->_tuberia->msg_SQLWorkerProcess_notificarProgresoLlamada(array(
                'datetime_entry'        =>  date('Y-m-d H:i:s'),
                'new_status'            =>  'Failure',
                'id_campaign_outgoing'  =>  $idCampaign,
                'id_call_outgoing'      =>  $idCall,
            ));
        }

        $this->_log->output("WARN: ".__METHOD__.": campaña $idCampaign cerró ".
            count($filas)." llamadas órfãs por ausencia de agente logado.");
    }

    /**
     * Libera llamadas realmente PRESAS (não interfere em discagem ativa).
     *
     * Casos tratados:
     * 1) Status transitório (Placing/Dialing/...) COM end_time já preenchido
     *    → inconsistência/fantasma; discagem ativa NUNCA tem end_time.
     * 2) Status transitório SEM end_time, antigo (> timeout), sem current_calls
     *    → watchdog clássico (já existia).
     *
     * IMPORTANTE: o timeout do caso 2 NÃO pode ser curto. Chamadas reais via
     * dialplan/Local+fila ficam em Placing/Ringing por mais tempo antes do Link.
     */
    private function _liberarLlamadasAtascadas($idCampaign)
    {
        $iTimeoutOriginate = 0;
        if (is_object($this->_configDB)) {
            $iTimeoutOriginate = (int)$this->_configDB->dialer_timeout_originate;
        }
        // Se timeout_originate = 0 (ilimitado), usa 120s. Caso contrário,
        // espera o próprio timeout de originate + folga de 45s.
        $iTimeoutSeg = ($iTimeoutOriginate > 0)
            ? max(90, $iTimeoutOriginate + 45)
            : 120;

        // --- Caso 1: preso com end_time já setado (status fantasma) ---
        // Inclui também Placing/Dialing antigos com end_time: evita slot fantasma eterno.
        $sPeticionSQLInc = <<<SQL_LISTAR_FANTASMA_ENDTIME
SELECT c.id
FROM calls c
WHERE
    c.id_campaign = ?
    AND c.status IN ('Placing', 'Dialing', 'Ringing', 'OnQueue')
    AND c.end_time IS NOT NULL
SQL_LISTAR_FANTASMA_ENDTIME;
        $sthInc = $this->_db->prepare($sPeticionSQLInc);
        $sthInc->execute(array($idCampaign));
        $idsFantasma = $sthInc->fetchAll(PDO::FETCH_COLUMN, 0);
        $sthInc->closeCursor();

        if (count($idsFantasma) > 0) {
            $sFix = <<<SQL_FIX_FANTASMA_ENDTIME
UPDATE calls
SET
    status = 'Failure',
    failure_cause_txt = COALESCE(failure_cause_txt, 'stale_status_with_end_time')
WHERE id_campaign = ?
    AND id = ?
    AND status IN ('Placing', 'Dialing', 'Ringing', 'OnQueue')
    AND end_time IS NOT NULL
SQL_FIX_FANTASMA_ENDTIME;
            $sthFix = $this->_db->prepare($sFix);
            $iFix = 0;
            foreach ($idsFantasma as $idCall) {
                $sthFix->execute(array($idCampaign, $idCall));
                if ($sthFix->rowCount() <= 0) {
                    continue;
                }
                $iFix++;
                $this->_tuberia->msg_SQLWorkerProcess_notificarProgresoLlamada(array(
                    'datetime_entry'        =>  date('Y-m-d H:i:s'),
                    'new_status'            =>  'Failure',
                    'failure_cause_txt'     =>  'stale_status_with_end_time',
                    'id_campaign_outgoing'  =>  $idCampaign,
                    'id_call_outgoing'      =>  $idCall,
                ));
            }
            if ($iFix > 0) {
                $this->_log->output("WARN: ".__METHOD__.": campaña $idCampaign liberó ".
                    "$iFix llamadas PRESAS (status transitório com end_time).");
            }
        }

        // --- Caso 2: watchdog clássico (sem end_time, antigo, sem current_calls) ---
        // Além de marcar Failure no DB, DESLIGA canais Asterisk/Mcall ativos
        // para o telefone — senão Dial(...,300) mantém o tronco cobrando.
        $sPeticionSQL = <<<SQL_LISTAR_ATASCADAS
SELECT c.id, c.phone
FROM calls c
LEFT JOIN current_calls cc ON cc.id_call = c.id
WHERE
    c.id_campaign = ?
    AND c.status IN ('Placing', 'Dialing', 'Ringing', 'OnQueue')
    AND c.end_time IS NULL
    AND c.start_time IS NULL
    AND c.datetime_originate IS NOT NULL
    AND c.datetime_originate < DATE_SUB(NOW(), INTERVAL ? SECOND)
    AND cc.id IS NULL
SQL_LISTAR_ATASCADAS;
        $sthList = $this->_db->prepare($sPeticionSQL);
        $sthList->execute(array($idCampaign, $iTimeoutSeg));
        $filasAtascadas = $sthList->fetchAll(PDO::FETCH_ASSOC);
        $sthList->closeCursor();

        if (count($filasAtascadas) <= 0) return;

        $sPeticionSQL = <<<SQL_LIBERAR_ATASCADAS
UPDATE calls
SET
    status = 'Failure',
    failure_cause_txt = 'Dialer watchdog timeout',
    end_time = IFNULL(end_time, NOW())
WHERE id_campaign = ?
    AND id = ?
    AND status IN ('Placing', 'Dialing', 'Ringing', 'OnQueue')
    AND end_time IS NULL
    AND start_time IS NULL
SQL_LIBERAR_ATASCADAS;
        $sth = $this->_db->prepare($sPeticionSQL);
        $iLiberadas = 0;
        foreach ($filasAtascadas as $filaAtascada) {
            $idCall = (int)$filaAtascada['id'];
            $sPhone = isset($filaAtascada['phone']) ? (string)$filaAtascada['phone'] : '';
            $sth->execute(array($idCampaign, $idCall));
            if ($sth->rowCount() <= 0) {
                continue;
            }
            $iLiberadas++;

            // Corta cobrança no tronco imediatamente (Local + SIP/Mcall)
            $this->_colgarCanaisDiscagemPorTelefone($sPhone);

            $this->_tuberia->msg_SQLWorkerProcess_notificarProgresoLlamada(array(
                'datetime_entry'        =>  date('Y-m-d H:i:s'),
                'new_status'            =>  'Failure',
                'id_campaign_outgoing'  =>  $idCampaign,
                'id_call_outgoing'      =>  $idCall,
            ));
        }

        if ($iLiberadas > 0) {
            $this->_log->output("WARN: ".__METHOD__.": campaña $idCampaign liberó ".
                $iLiberadas." llamadas atascadas por timeout de watchdog ({$iTimeoutSeg}s).");
        }
    }

    /**
     * Após atendimento (Success), o tronco AMD pode continuar reportando Queue().
     * Só colga tronco zumbi quando o agente já não está em conversa ativa.
     */
    private function _liberarTrunkZombiePosAtendimiento($infoCampania)
    {
        $idCampaign = (int)$infoCampania['id'];
        $iPromedio = isset($infoCampania['promedio']) ? (int)$infoCampania['promedio'] : 60;
        // Grace alto: evita derrubar conversas normais (~2min). Só limpa registros muito antigos.
        $iGraceSec = max(600, $iPromedio * 5);

        $sPeticionSQL = <<<SQL_SUCCESS_SEM_FIM
SELECT c.id, cc.id AS cc_id, cc.Channel, cc.ChannelClient
FROM calls c
INNER JOIN current_calls cc ON cc.id_call = c.id
WHERE c.id_campaign = ?
    AND c.status = 'Success'
    AND c.end_time IS NULL
    AND c.start_time IS NOT NULL
    AND c.start_time < DATE_SUB(NOW(), INTERVAL ? SECOND)
SQL_SUCCESS_SEM_FIM;
        $sthList = $this->_db->prepare($sPeticionSQL);
        $sthList->execute(array($idCampaign, $iGraceSec));
        $filas = $sthList->fetchAll(PDO::FETCH_ASSOC);
        $sthList->closeCursor();

        foreach ($filas as $fila) {
            $idCall = (int)$fila['id'];
            $sTrunk = isset($fila['ChannelClient']) ? trim((string)$fila['ChannelClient']) : '';
            $sAgente = isset($fila['Channel']) ? trim((string)$fila['Channel']) : '';

            if ($this->_canalAgenteEmConversacaoAtiva($sAgente)) {
                continue;
            }
            if ($this->_canalEstaEmBridgeAtivo($sAgente) || $this->_canalEstaEmBridgeAtivo($sTrunk)) {
                continue;
            }
            if ($sAgente !== '' && $this->_canalAsteriskExiste($sAgente)) {
                continue;
            }

            if ($sTrunk !== '' && $this->_canalExisteEnAplicacaoQueue($sTrunk)) {
                $this->_log->output("WARN: ".__METHOD__.": campaña $idCampaign call=$idCall ".
                    "tronco zumbi em Queue sem agente ativo ($sTrunk), solicitando hangup.");
                $this->_solicitarHangupCanal($sTrunk);
                continue;
            }

            if ($sTrunk !== '' && $this->_canalAsteriskExiste($sTrunk)) {
                continue;
            }

            $this->_finalizarLlamadaSuccessSemCanal($idCampaign, $idCall);
        }
    }

    private function _obterSaidaCoreShowChannel($sChannel)
    {
        $sChannel = trim((string)$sChannel);
        if ($sChannel === '') {
            return '';
        }

        if (preg_match('/-\d{8,}$/', $sChannel)) {
            $sCanalConsulta = $sChannel;
        } else {
            $sCanalConsulta = $this->_resolverCanalAtivoPorInterface($sChannel);
            if ($sCanalConsulta === '') {
                return '';
            }
        }

        $cmd = '/usr/sbin/asterisk -rx '.escapeshellarg('core show channel '.$sCanalConsulta).' 2>/dev/null';
        $out = shell_exec($cmd);
        if (!is_string($out) || trim($out) === '' || stripos($out, 'is not a known channel') !== FALSE) {
            return '';
        }

        return $out;
    }

    /**
     * Agente PJSIP/SIP ainda em conversa (Up/Ring) — nunca derrubar o tronco neste caso.
     */
    private function _canalAgenteEmConversacaoAtiva($sChannel)
    {
        $out = $this->_obterSaidaCoreShowChannel($sChannel);
        if ($out === '') {
            return FALSE;
        }

        return (bool)preg_match('/State:\s*(Up|Ring|Ringing)\b/i', $out);
    }

    private function _canalAsteriskExiste($sChannel)
    {
        $sChannel = trim((string)$sChannel);
        if ($sChannel === '') return FALSE;

        $cmd = '/usr/sbin/asterisk -rx '.escapeshellarg('core show channel '.$sChannel).' 2>/dev/null';
        $out = shell_exec($cmd);
        if (!is_string($out) || trim($out) === '') {
            $sResolvido = $this->_resolverCanalAtivoPorInterface($sChannel);
            if ($sResolvido === '') return FALSE;
            $cmd = '/usr/sbin/asterisk -rx '.escapeshellarg('core show channel '.$sResolvido).' 2>/dev/null';
            $out = shell_exec($cmd);
            if (!is_string($out) || trim($out) === '') return FALSE;
        }

        return (stripos($out, 'is not a known channel') === FALSE);
    }

    private function _resolverCanalAtivoPorInterface($sInterface)
    {
        $sInterface = trim((string)$sInterface);
        if ($sInterface === '' || preg_match('/-\d{8,}$/', $sInterface)) {
            return '';
        }

        $cmd = '/usr/sbin/asterisk -rx '.escapeshellarg('core show channels concise').' 2>/dev/null';
        $out = shell_exec($cmd);
        if (!is_string($out) || trim($out) === '') return '';

        $sPrefix = $sInterface.'-';
        foreach (explode("\n", $out) as $sLinha) {
            $sLinha = trim($sLinha);
            if ($sLinha === '') continue;
            $sNome = strtok($sLinha, '!');
            if ($sNome !== FALSE && strpos($sNome, $sPrefix) === 0) {
                return $sNome;
            }
        }

        return '';
    }

    private function _canalEstaEmBridgeAtivo($sChannel)
    {
        $out = $this->_obterSaidaCoreShowChannel($sChannel);
        if ($out === '') {
            return FALSE;
        }

        if (preg_match('/Bridge ID:\s*(\S+)/i', $out, $m)) {
            $sBridge = strtolower(trim($m[1]));
            if ($sBridge !== '' && !preg_match('/^(not|\(not|<none>)/i', $sBridge)) {
                return TRUE;
            }
        }
        if (preg_match('/Bridged Channel:\s*(\S+)/i', $out, $m)) {
            $sBridged = trim($m[1]);
            if ($sBridged !== '' && !preg_match('/^<none>$/i', $sBridged)) {
                return TRUE;
            }
        }

        return FALSE;
    }

    private function _canalExisteEnAplicacaoQueue($sChannel)
    {
        if (!$this->_canalAsteriskExiste($sChannel)) return FALSE;

        $cmd = '/usr/sbin/asterisk -rx '.escapeshellarg('core show channel '.$sChannel).' 2>/dev/null';
        $out = shell_exec($cmd);
        if (!is_string($out)) return FALSE;

        return (bool)preg_match('/Application:\s*Queue\b|AppQueue/i', $out);
    }

    private function _solicitarHangupCanal($sChannel)
    {
        $sChannel = trim((string)$sChannel);
        if ($sChannel === '') return;

        if (!is_null($this->_ami)) {
            $r = $this->_ami->Hangup($sChannel);
            if (isset($r['Response']) && $r['Response'] === 'Success') return;
        }

        shell_exec('/usr/sbin/asterisk -rx '.escapeshellarg('channel request hangup '.$sChannel).' 2>/dev/null');
    }

    /**
     * Desliga canais Local/{telefone}@* e pernas SIP/Mcall* associadas ao número.
     * Impede que Dial(...,TRUNK_RING_TIMER=300) continue cobrando no tronco após
     * a chamada já ter sido dada como Failure/órfã no banco.
     */
    private function _colgarCanaisDiscagemPorTelefone($sPhone)
    {
        $sPhone = preg_replace('/\D+/', '', (string)$sPhone);
        if ($sPhone === '' || strlen($sPhone) < 8) {
            return;
        }

        $cmd = '/usr/sbin/asterisk -rx '.escapeshellarg('core show channels concise').' 2>/dev/null';
        $out = shell_exec($cmd);
        if (!is_string($out) || trim($out) === '') {
            return;
        }

        $canais = array();
        foreach (explode("\n", $out) as $sLinha) {
            $sLinha = trim($sLinha);
            if ($sLinha === '') {
                continue;
            }
            $sNome = strtok($sLinha, '!');
            if ($sNome === FALSE || $sNome === '') {
                continue;
            }

            $bLocalPhone = (bool)preg_match(
                '#^Local/'.preg_quote($sPhone, '#').'@#',
                $sNome
            );
            $bTrunkMcall = (bool)preg_match('#^(SIP|PJSIP)/Mcall#i', $sNome)
                && (strpos($sLinha, $sPhone) !== FALSE);

            if ($bLocalPhone || $bTrunkMcall) {
                $canais[$sNome] = TRUE;
            }
        }

        foreach (array_keys($canais) as $sChannel) {
            $this->_log->output('WARN: '.__METHOD__.
                ": hangup canal preso $sChannel (phone=$sPhone) para cortar cobrança no tronco.");
            $this->_solicitarHangupCanal($sChannel);
        }
    }

    private function _finalizarLlamadaSuccessSemCanal($idCampaign, $idCall)
    {
        $sPeticionSQL = <<<SQL_FECHAR_SUCCESS
UPDATE calls
SET end_time = IFNULL(end_time, NOW())
WHERE id_campaign = ? AND id = ? AND status = 'Success' AND end_time IS NULL
SQL_FECHAR_SUCCESS;
        $sth = $this->_db->prepare($sPeticionSQL);
        $sth->execute(array($idCampaign, $idCall));

        $sthDel = $this->_db->prepare('DELETE FROM current_calls WHERE id_call = ?');
        $sthDel->execute(array($idCall));

        $this->_tuberia->msg_SQLWorkerProcess_notificarProgresoLlamada(array(
            'datetime_entry'        =>  date('Y-m-d H:i:s'),
            'new_status'            =>  'Hangup',
            'id_campaign_outgoing'  =>  $idCampaign,
            'id_call_outgoing'      =>  $idCall,
        ));

        $this->_log->output("WARN: ".__METHOD__.": campaña $idCampaign call=$idCall ".
            "fechada em DB (Success sem end_time e sem canal ativo).");
    }

    /**
     * Contar llamadas salientes actualmente en curso para una campaña.
     *
     * Só conta chamada VIVA: end_time IS NULL.
     * Placing/Dialing/... com end_time já preenchido é status fantasma (preso)
     * e NÃO deve consumir slot — discagem ativa nunca tem end_time.
     */
    private function _contarLlamadasEnCursoCampania($idCampaign)
    {
        $sPeticionSQL = <<<SQL_LLAMADAS_EN_CURSO
SELECT COUNT(*) AS N
FROM calls
WHERE id_campaign = ?
    AND end_time IS NULL
    AND status IN ("Placing", "Dialing", "Ringing", "OnQueue", "OnHold", "Success")
SQL_LLAMADAS_EN_CURSO;
        $recordset = $this->_db->prepare($sPeticionSQL);
        $recordset->execute(array($idCampaign));
        $iTotal = $recordset->fetch(PDO::FETCH_COLUMN, 0);
        $recordset->closeCursor();
        return (int)$iTotal;
    }

    /**
     * Teto de discagens simultâneas: menor valor entre max_canales e linhas de tronco.
     */
    private function _calcularTopeConcorrenciaCampania($infoCampania, $listaTroncos)
    {
        $iMaxCanales = isset($infoCampania['max_canales']) ? (int)$infoCampania['max_canales'] : 0;
        if ($iMaxCanales <= 0) {
            $iMaxCanales = PREDICTIVE_AMD_MAX_CANALES;
        }

        $iMaxPorTronco = $this->_leerMaxChamadasPorTronco($infoCampania);
        $iLinhasTronco = 0;
        if (is_array($listaTroncos)) {
            foreach ($listaTroncos as $sTrunk) {
                if (!is_null($sTrunk) && trim((string)$sTrunk) !== '') {
                    $iLinhasTronco += $iMaxPorTronco;
                }
            }
        }
        if ($iLinhasTronco <= 0) {
            $iLinhasTronco = $iMaxPorTronco;
        }

        return min($iMaxCanales, $iLinhasTronco);
    }

    /**
     * Segundos desde a última chamada finalizada da campanha (proxy de ociosidade do agente).
     */
    private function _leerSegundosOciosidadCampania($idCampaign)
    {
        $sPeticionSQL = <<<SQL_OCIOSIDAD
SELECT TIMESTAMPDIFF(
    SECOND,
    MAX(COALESCE(end_time, start_time, datetime_originate)),
    NOW()
) AS idle_sec
FROM calls
WHERE
    id_campaign = ?
    AND status IS NOT NULL
    AND status NOT IN ('Placing', 'Dialing', 'Ringing', 'OnQueue', 'OnHold')
    AND COALESCE(end_time, start_time, datetime_originate) IS NOT NULL
SQL_OCIOSIDAD;
        $recordset = $this->_db->prepare($sPeticionSQL);
        $recordset->execute(array($idCampaign));
        $iIdle = $recordset->fetch(PDO::FETCH_COLUMN, 0);
        $recordset->closeCursor();
        if ($iIdle === FALSE || is_null($iIdle)) {
            return 0;
        }
        return max(0, (int)$iIdle);
    }

    /**
     * Corrige predição quando PJSIP/WebRTC não reporta agente como INUSE na fila Asterisk.
     * Usa chamadas em atendimento (Success/OnHold sem end_time) como fonte de verdade.
     */
    private function _corrigirPredicaoAgentesOcupados($infoCampania, &$resumenPrediccion, &$agentesOcupadosSegundos)
    {
        $aDuracaoAtivas = $this->_leerDuracaoChamadasAtivasAgente($infoCampania['id']);
        $iEmAtendimento = count($aDuracaoAtivas);
        if ($iEmAtendimento <= 0) {
            return;
        }

        $iLivresReportados = isset($resumenPrediccion['AGENTES_LIBRES'])
            ? (int)$resumenPrediccion['AGENTES_LIBRES']
            : 0;
        if ($iLivresReportados > 0) {
            $resumenPrediccion['AGENTES_LIBRES'] = max(0, $iLivresReportados - $iEmAtendimento);
        }

        if (!is_array($agentesOcupadosSegundos) || count($agentesOcupadosSegundos) <= 0) {
            $agentesOcupadosSegundos = $aDuracaoAtivas;
        } else {
            $agentesOcupadosSegundos = array_values(array_unique(array_merge(
                $agentesOcupadosSegundos,
                $aDuracaoAtivas
            )));
        }
    }

    /**
     * Duração em segundos das chamadas em atendimento ativo (agente já linkado).
     */
    private function _leerDuracaoChamadasAtivasAgente($idCampaign)
    {
        $sPeticionSQL = <<<SQL_DURACAO_ATIVA
SELECT TIMESTAMPDIFF(
    SECOND,
    COALESCE(start_time, datetime_originate),
    NOW()
) AS sec
FROM calls
WHERE id_campaign = ?
    AND status IN ("Success", "OnHold")
    AND end_time IS NULL
    AND COALESCE(start_time, datetime_originate) IS NOT NULL
ORDER BY sec DESC
SQL_DURACAO_ATIVA;
        $recordset = $this->_db->prepare($sPeticionSQL);
        $recordset->execute(array($idCampaign));
        $aDuracao = array();
        foreach ($recordset->fetchAll(PDO::FETCH_ASSOC) as $tupla) {
            if (isset($tupla['sec']) && (int)$tupla['sec'] >= 0) {
                $aDuracao[] = (int)$tupla['sec'];
            }
        }
        $recordset->closeCursor();
        return $aDuracao;
    }

    /**
     * Clientes aguardando na fila (fonte DB, complementa AMI QueueEntry).
     */
    private function _contarClientesEsperaCampania($idCampaign)
    {
        $sPeticionSQL = <<<SQL_ESPERA_FILA
SELECT COUNT(*) AS N
FROM calls
WHERE id_campaign = ?
    AND status = "OnQueue"
    AND end_time IS NULL
SQL_ESPERA_FILA;
        $recordset = $this->_db->prepare($sPeticionSQL);
        $recordset->execute(array($idCampaign));
        $iTotal = (int)$recordset->fetch(PDO::FETCH_COLUMN, 0);
        $recordset->closeCursor();
        return max(0, $iTotal);
    }

    /**
     * Idade em segundos da chamada mais antiga ainda em pipeline (discagem/AMD/fila).
     */
    private function _leerSegundosPipelineMaisAntigo($idCampaign)
    {
        $sPeticionSQL = <<<SQL_PIPELINE_IDADE
SELECT TIMESTAMPDIFF(
    SECOND,
    MIN(COALESCE(datetime_originate, fecha_llamada, start_time)),
    NOW()
) AS sec
FROM calls
WHERE id_campaign = ?
    AND end_time IS NULL
    AND (
        status IN ("Placing", "Dialing", "Ringing", "OnQueue")
        OR (
            status = "Placing"
            AND datetime_originate IS NOT NULL
            AND datetime_originate >= DATE_SUB(NOW(), INTERVAL 45 SECOND)
        )
    )
SQL_PIPELINE_IDADE;
        $recordset = $this->_db->prepare($sPeticionSQL);
        $recordset->execute(array($idCampaign));
        $iSec = $recordset->fetch(PDO::FETCH_COLUMN, 0);
        $recordset->closeCursor();
        if ($iSec === FALSE || is_null($iSec)) {
            return 0;
        }
        return max(0, (int)$iSec);
    }

    /**
     * Ajusta ritmo de discagem: acelera com ociosidade ou conexão lenta; freia com fila.
     */
    private function _calcularRitmoAdaptativoPredictiveAmd($infoCampania, $resumenPrediccion, $iIdleSec, $iPipelinePreAgente, $iEmAtendimento = 0)
    {
        $iEsperaCola = max(
            (int)$resumenPrediccion['CLIENTES_ESPERA'],
            $this->_contarClientesEsperaCampania($infoCampania['id'])
        );
        $iPipelineWaitSec = $this->_leerSegundosPipelineMaisAntigo($infoCampania['id']);
        $iMaxCanalesCamp = isset($infoCampania['max_canales']) ? (int)$infoCampania['max_canales'] : 0;
        if ($iMaxCanalesCamp <= 0) {
            $iMaxCanalesCamp = PREDICTIVE_AMD_MAX_CANALES;
        }

        $aRitmo = array(
            'clientes_espera'       =>  $iEsperaCola,
            'pipeline_wait_sec'     =>  $iPipelineWaitSec,
            'ritmo'                 =>  'normal',
            'max_por_agente'        =>  1,
            'anticipation_ratio'    =>  PREDICTIVE_AMD_ANTICIPATION_RATIO,
        );

        if ($iEmAtendimento > 0) {
            $aRitmo['ritmo'] = 'agent-on-call';
            $aRitmo['max_por_agente'] = 0;
            return $aRitmo;
        }

        if ($iEsperaCola > 0) {
            $aRitmo['ritmo'] = 'queue-waiting';
            $aRitmo['max_por_agente'] = 0;
            return $aRitmo;
        }

        if ($iPipelinePreAgente > 0 && $iPipelineWaitSec >= PREDICTIVE_AMD_PIPELINE_WAIT_SLOW_SEC) {
            $aRitmo['ritmo'] = 'pipeline-backpressure';
            $aRitmo['max_por_agente'] = 0;
            return $aRitmo;
        }

        if ($iPipelinePreAgente > 0 && $iPipelineWaitSec >= PREDICTIVE_AMD_CONNECT_SLOW_SEC) {
            $aRitmo['ritmo'] = 'connect-slow-hold';
            $aRitmo['max_por_agente'] = 0;
            return $aRitmo;
        }

        if ($iIdleSec >= PREDICTIVE_AMD_IDLE_AGGRESSIVE_SEC && $iPipelinePreAgente <= 0) {
            $aRitmo['ritmo'] = 'idle-aggressive';
            $aRitmo['max_por_agente'] = $iMaxCanalesCamp;
            $aRitmo['anticipation_ratio'] = PREDICTIVE_AMD_ANTICIPATION_RATIO_BOOST;
            return $aRitmo;
        }

        if ($iIdleSec >= PREDICTIVE_AMD_IDLE_BOOST_SEC && $iPipelinePreAgente <= 0) {
            $aRitmo['ritmo'] = 'idle-boost';
            $aRitmo['max_por_agente'] = max(1, (int)ceil($iMaxCanalesCamp / 2));
            $aRitmo['anticipation_ratio'] = PREDICTIVE_AMD_ANTICIPATION_RATIO_IDLE;
            return $aRitmo;
        }

        if ($iPipelinePreAgente > 0 && $iPipelineWaitSec >= (int)round(PREDICTIVE_AMD_CONNECT_SLOW_SEC * 0.6)) {
            $aRitmo['ritmo'] = 'connect-slow-caution';
            $aRitmo['max_por_agente'] = 0;
        }

        return $aRitmo;
    }

    /**
     * Define quantas chamadas colocar no modo preditivo AMD.
     * Agente livre: discagem paralela imediata até min(max_canales, troncos).
     * Agente ocupado: 1 lead em pipeline (antecipação AMD após fração do promedio).
     */
    private function _resolverLimitesPredictiveAmd(
        $infoCampania,
        $listaTroncos,
        $resumenPrediccion,
        $agentesOcupadosSegundos,
        $iPipelinePreAgente)
    {
        $iTope = $this->_calcularTopeConcorrenciaCampania($infoCampania, $listaTroncos);
        $iMaxPorTronco = $this->_leerMaxChamadasPorTronco($infoCampania);
        $iLinhasTronco = 0;
        if (is_array($listaTroncos)) {
            foreach ($listaTroncos as $sTrunk) {
                if (!is_null($sTrunk) && trim((string)$sTrunk) !== '') {
                    $iLinhasTronco += $iMaxPorTronco;
                }
            }
        }
        if ($iLinhasTronco <= 0) {
            $iLinhasTronco = $iMaxPorTronco;
        }

        $iLlamadasEnCurso = $this->_contarLlamadasEnCursoCampania($infoCampania['id']);
        $iSlotsGlobais = max(0, $iTope - $iLlamadasEnCurso);
        $iIdleSec = $this->_leerSegundosOciosidadCampania($infoCampania['id']);

        if (!$this->_hayAgentesLogadosNaCola($infoCampania['queue'])) {
            return array(
                'idle_sec'              =>  $iIdleSec,
                'tope'                  =>  $iTope,
                'linhas_tronco'         =>  $iLinhasTronco,
                'ritmo'                 =>  'no-logged-in-agents',
                'clientes_espera'       =>  0,
                'pipeline_wait_sec'     =>  0,
                'anticipation_ratio'    =>  PREDICTIVE_AMD_ANTICIPATION_RATIO,
                'max_colocar'           =>  0,
                'boost'                 =>  FALSE,
                'mode'                  =>  'no-logged-in-agents',
            );
        }

        $iEmAtendimento = count($this->_leerDuracaoChamadasAtivasAgente($infoCampania['id']));
        if ($iEmAtendimento > 0) {
            // WebRTC/PJSIP pode reportar agente livre na fila durante atendimento.
            $resumenPrediccion['AGENTES_LIBRES'] = 0;
        }

        $iAgentesLibres = (int)$resumenPrediccion['AGENTES_LIBRES'];
        $aRitmo = $this->_calcularRitmoAdaptativoPredictiveAmd(
            $infoCampania,
            $resumenPrediccion,
            $iIdleSec,
            $iPipelinePreAgente,
            $iEmAtendimento);

        $aBase = array(
            'idle_sec'              =>  $iIdleSec,
            'tope'                  =>  $iTope,
            'linhas_tronco'         =>  $iLinhasTronco,
            'ritmo'                 =>  $aRitmo['ritmo'],
            'clientes_espera'       =>  $aRitmo['clientes_espera'],
            'pipeline_wait_sec'     =>  $aRitmo['pipeline_wait_sec'],
            'anticipation_ratio'    =>  $aRitmo['anticipation_ratio'],
        );

        if ((int)$aRitmo['max_por_agente'] <= 0) {
            return array_merge($aBase, array(
                'max_colocar'   =>  0,
                'boost'         =>  FALSE,
                'mode'          =>  $aRitmo['ritmo'],
            ));
        }

        // Agente livre: só disca se não há conversa ativa no banco (evita sobreposição WebRTC).
        if ($iAgentesLibres > 0 && $iEmAtendimento <= 0) {
            $iMaxCanalesCamp = isset($infoCampania['max_canales']) ? (int)$infoCampania['max_canales'] : 0;
            if ($iMaxCanalesCamp <= 0) {
                $iMaxCanalesCamp = PREDICTIVE_AMD_MAX_CANALES;
            }
            $iPorAgenteLivre = max(1, (int)$aRitmo['max_por_agente']);
            $iMaxColocarAgente = min(
                $iMaxCanalesCamp,
                $iPorAgenteLivre * max(1, $iAgentesLibres),
                $iSlotsGlobais,
                max(0, $iTope - $iPipelinePreAgente)
            );
            $bBoost = in_array($aRitmo['ritmo'], array('idle-boost', 'idle-aggressive'), TRUE);
            return array_merge($aBase, array(
                'max_colocar'   =>  max(0, $iMaxColocarAgente),
                'boost'         =>  $bBoost,
                'mode'          =>  'agent-free-'.$aRitmo['ritmo'],
            ));
        }

        // Agente em atendimento: bloqueia se já há chamada ativa linkada ao agente.
        if ($iEmAtendimento > 0 && $iPipelinePreAgente >= PREDICTIVE_AMD_MAX_PIPELINE) {
            return array_merge($aBase, array(
                'max_colocar'   =>  0,
                'boost'         =>  FALSE,
                'mode'          =>  'agent-on-call-blocked',
            ));
        }

        // Agente em atendimento: antecipa 1 lead quando a conversa atinge o umbral AMD.
        $iMaxPredecidos = $this->_calcularMaxPredecidosPredictiveAmd(
            $resumenPrediccion,
            $agentesOcupadosSegundos,
            $infoCampania,
            $iPipelinePreAgente,
            $aRitmo['anticipation_ratio']);
        $iPipelineCap = max(0, PREDICTIVE_AMD_MAX_PIPELINE - $iPipelinePreAgente);

        return array_merge($aBase, array(
            'max_colocar'   =>  max(0, min($iSlotsGlobais, $iMaxPredecidos, $iPipelineCap)),
            'boost'         =>  FALSE,
            'mode'          =>  'agent-busy-anticipation',
        ));
    }

    /**
     * Calcula quantas discagens preditivas AMD são seguras neste ciclo (modo conservador).
     * Regras: nunca com cliente na fila; respeita teto de pipeline; agente livre
     * disca imediatamente; agente ocupado só antecipa após fração do promedio.
     */
    private function _calcularMaxPredecidosPredictiveAmd(
        $resumenPrediccion,
        $agentesOcupadosSegundos,
        $infoCampania,
        $iPipelinePreAgente,
        $fAnticipationRatio = NULL)
    {
        if ((int)$resumenPrediccion['CLIENTES_ESPERA'] > 0) {
            return 0;
        }
        if ($this->_contarClientesEsperaCampania($infoCampania['id']) > 0) {
            return 0;
        }
        if ($iPipelinePreAgente >= PREDICTIVE_AMD_MAX_PIPELINE) {
            return 0;
        }

        $iAgentesLibres = (int)$resumenPrediccion['AGENTES_LIBRES'];
        $iAgentesPorDesocupar = is_array($resumenPrediccion['AGENTES_POR_DESOCUPAR'])
            ? count($resumenPrediccion['AGENTES_POR_DESOCUPAR'])
            : (int)$resumenPrediccion['AGENTES_POR_DESOCUPAR'];

        if ($iAgentesLibres > 0) {
            return max(1, $iAgentesLibres + $iAgentesPorDesocupar);
        }

        if ($iAgentesPorDesocupar > 0) {
            return min(1, $iAgentesPorDesocupar);
        }

        if (!is_array($agentesOcupadosSegundos) || count($agentesOcupadosSegundos) <= 0) {
            return 0;
        }

        $iPromedio = isset($infoCampania['promedio']) ? (int)$infoCampania['promedio'] : 0;
        if ($iPromedio < PREDICTIVE_AMD_PROMEDIO_MINIMO) {
            $iPromedio = PREDICTIVE_AMD_PROMEDIO_MINIMO;
        }
        if (is_null($fAnticipationRatio) || $fAnticipationRatio <= 0 || $fAnticipationRatio > 1) {
            $fAnticipationRatio = PREDICTIVE_AMD_ANTICIPATION_RATIO;
        }
        $iUmbralAnticipacion = (int)round($iPromedio * $fAnticipationRatio);
        $iMaxOcupacion = max($agentesOcupadosSegundos);
        if ($iMaxOcupacion >= $iUmbralAnticipacion) {
            return 1;
        }

        return 0;
    }

    /**
     * Chamadas em pipeline antes de conectar ao agente (AMD, toque, fila).
     */
    private function _contarLlamadasPipelinePreAgente($idCampaign)
    {
        $sPeticionSQL = <<<SQL_PIPELINE_PRE_AGENTE
SELECT COUNT(*) AS N
FROM calls
WHERE id_campaign = ?
    AND end_time IS NULL
    AND (
        status IN ("Dialing", "Ringing", "OnQueue")
        OR (
            status = "Placing"
            AND datetime_originate IS NOT NULL
            AND datetime_originate >= DATE_SUB(NOW(), INTERVAL 45 SECOND)
        )
    )
SQL_PIPELINE_PRE_AGENTE;
        $recordset = $this->_db->prepare($sPeticionSQL);
        $recordset->execute(array($idCampaign));
        $iTotal = $recordset->fetch(PDO::FETCH_COLUMN, 0);
        $recordset->closeCursor();
        return (int)$iTotal;
    }

    // Construir la cadena de variables, con separador adecuado según versión Asterisk
    private function _construirCadenaVariables($listaVar)
    {
        // "ID_CAMPAIGN={$infoCampania->id}|ID_CALL={$tupla->id}|NUMBER={$tupla->phone}|QUEUE={$infoCampania->queue}|CONTEXT={$infoCampania->context}",
        $lista = array();
        foreach ($listaVar as $sKey => $sVal) {
            $lista[] = "{$sKey}={$sVal}";
        }
        return $this->_construirListaParametros($lista);
    }

    private function _construirListaParametros($listaVar)
    {
        $versionMinima = array(1, 6, 0);
        while (count($versionMinima) < count($this->_asteriskVersion))
            array_push($versionMinima, 0);
        while (count($versionMinima) > count($this->_asteriskVersion))
            array_push($this->_asteriskVersion, 0);
        $sSeparador = ($this->_asteriskVersion >= $versionMinima) ? ',' : '|';
        return implode($sSeparador, $listaVar);
    }

    /**************************************************************************/

    public function msg_verificarFinLlamadasAgendables($sFuente, $sDestino,
        $sNombreMensaje, $iTimestamp, $datos)
    {
        if ($this->DEBUG) {
            $this->_log->output('DEBUG: '.__METHOD__.' - '.print_r($datos, 1));
        }
        call_user_func_array(array($this, '_verificarFinLlamadasAgendables'), $datos);
    }

    public function msg_finalizando($sFuente, $sDestino, $sNombreMensaje, $iTimestamp, $datos)
    {
        $this->_log->output('INFO: recibido mensaje de finalización, se detienen campañas...');
        $this->_tuberia->msg_HubProcess_finalizacionTerminada();
        $this->_finalizandoPrograma = TRUE;
    }

    /**************************************************************************/

    private function _verificarFinLlamadasAgendables($sAgente, $id_campania)
    {
        $l = $this->_contarLlamadasAgendablesReserva($id_campania, $sAgente);
        if ($l['AHORA'] == 0 && $l['RESERVA'] == 0) {
            /* Por ahora el agente ya no tiene llamadas agendables y se debe
             * reducir la cuenta de pausas del agente. Si la cuenta es 1,
             * entonces se debe quitar la pausa real. */
            if ($this->DEBUG) {
                $this->_log->output('DEBUG: '.__METHOD__.': el siguiente agente '.
                    'no tiene más llamadas agendadas: '.$sAgente);
            }
            $this->_tuberia->msg_AMIEventProcess_quitarReservaAgente($sAgente);
        }
    }
}
?>
