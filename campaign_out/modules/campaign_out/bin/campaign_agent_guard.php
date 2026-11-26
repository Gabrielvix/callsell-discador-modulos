<?php

if (php_sapi_name() !== 'cli') {
    exit(1);
}

chdir('/var/www/html');
set_include_path('/var/www/html'.PATH_SEPARATOR.get_include_path());

require_once 'libs/misc.lib.php';
load_default_timezone();

require_once 'libs/paloSantoDB.class.php';
require_once 'modules/agent_console/libs/issabel2.lib.php';
require_once '/var/www/html/modules/agent_console/configs/default.conf.php';
require_once '/var/www/html/modules/agent_console/libs/paloSantoConsola.class.php';

global $arrConf;
if (!is_array($arrConf)) {
    $arrConf = array();
}
if (!isset($arrConf['cadena_dsn']) || $arrConf['cadena_dsn'] === '') {
    $arrConf['cadena_dsn'] = "mysql://asterisk:asterisk@localhost/call_center";
}

define('GUARD_DEBUG_LOG_ENABLED', FALSE);
define('GUARD_DEBUG_LOG_FILE', '/tmp/campaign_agent_guard.log');
define('GUARD_LOCK_FILE', '/tmp/campaign_agent_guard.lock');
// Cron do root costuma ter PATH sem /usr/sbin — path absoluto evita "asterisk: command not found".
define('ASTERISK_BIN', '/usr/sbin/asterisk');

$guardLockHandle = fopen(GUARD_LOCK_FILE, 'c');
if ($guardLockHandle === FALSE || !flock($guardLockHandle, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$dsn = 'mysql:host=localhost;dbname=call_center;charset=utf8';
$dbUser = 'asterisk';
$dbPass = 'asterisk';

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, array(
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ));
} catch (Exception $e) {
    fwrite(STDERR, "Unable to connect call_center DB: ".$e->getMessage().PHP_EOL);
    exit(1);
}

$hasPauseColumn = campaignColumnExists($pdo, 'pause_if_no_available_agent');
$hasAutoPauseColumn = campaignColumnExists($pdo, 'auto_paused_no_agent');
guardLog('init', 'guard execution started');
if (!$hasPauseColumn || !$hasAutoPauseColumn) {
    guardLog('init', 'required columns missing, exiting');
    exit(0);
}

$hasPredictiveColumn = campaignColumnExists($pdo, 'predictive_amd');
$predictiveSelect = $hasPredictiveColumn ? 'predictive_amd' : '0 AS predictive_amd';
$sql = "SELECT id, queue, estatus, pause_if_no_available_agent, auto_paused_no_agent,
        datetime_init, datetime_end, daytime_init, daytime_end, retries, retry_after_seconds,
        $predictiveSelect
    FROM campaign
    WHERE pause_if_no_available_agent = 1 AND estatus IN ('A', 'I')";
$campaigns = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
guardLog('init', 'campaigns matched='.count($campaigns));

foreach ($campaigns as $campaign) {
    $queue = trim((string)$campaign['queue']);
    if ($queue === '') {
        continue;
    }

    $campaignId = (int)$campaign['id'];
    $withinWindow = campaignIsWithinScheduleWindow($campaign);
    $debug = array();
    $usePredictiveAmd = isset($campaign['predictive_amd']) && (int)$campaign['predictive_amd'] === 1;
    $available = $usePredictiveAmd
        ? hasPredictiveAgentForQueue($queue, $debug)
        : hasEligibleAgentForQueue($queue, $debug);
    $queueReadOk = !isset($debug['queue_read_ok']) || (int)$debug['queue_read_ok'] === 1;
    $hasLoggedMember = guardQueueHasLoggedMember($queue, $debug);
    $hasDialableContacts = campaignHasDialableContacts(
        $pdo,
        $campaignId,
        (int)$campaign['retries'],
        isset($campaign['retry_after_seconds']) ? (int)$campaign['retry_after_seconds'] : 60
    );
    $isActive = ($campaign['estatus'] === 'A');

    guardLog('campaign-check', sprintf(
        'id=%d queue=%s estatus=%s available=%d loggedMember=%d dialable=%d source=%s activeExts=%s loggedExts=%s freeExts=%s onlineExts=%s',
        $campaignId,
        $queue,
        $campaign['estatus'],
        $available ? 1 : 0,
        $hasLoggedMember ? 1 : 0,
        $hasDialableContacts ? 1 : 0,
        isset($debug['source']) ? $debug['source'] : 'none',
        isset($debug['active_extensions']) ? implode(',', $debug['active_extensions']) : '',
        isset($debug['logged_extensions']) ? implode(',', $debug['logged_extensions']) : '',
        isset($debug['free_extensions']) ? implode(',', $debug['free_extensions']) : '',
        isset($debug['online_extensions']) ? implode(',', $debug['online_extensions']) : ''
    ));
    guardLog('campaign-check', sprintf(
        'id=%d withinWindow=%d now=%s rangeDate=%s..%s rangeTime=%s..%s',
        $campaignId,
        $withinWindow ? 1 : 0,
        date('Y-m-d H:i:s'),
        $campaign['datetime_init'],
        $campaign['datetime_end'],
        $campaign['daytime_init'],
        $campaign['daytime_end']
    ));

    if ($isActive && (
        !$withinWindow ||
        !$hasDialableContacts ||
        (!$available && $queueReadOk && !$hasLoggedMember)
    )) {
        $autoPaused = $available ? 0 : 1;
        $stmt = $pdo->prepare("UPDATE campaign SET estatus = 'I', auto_paused_no_agent = ? WHERE id = ? AND estatus = 'A'");
        $stmt->execute(array($autoPaused, $campaignId));
        $reason = !$withinWindow
            ? 'outside-window'
            : (!$hasDialableContacts ? 'no-dialable-contacts' : ($queueReadOk ? 'no-logged-in-member' : 'queue-state-read-failed-keep-active'));
        guardLog('campaign-action', "id=$campaignId action=auto-pause reason=$reason");
        continue;
    }

    if (!$isActive && $available && $withinWindow && $hasDialableContacts) {
        $stmt = $pdo->prepare("UPDATE campaign SET estatus = 'A', auto_paused_no_agent = 0 WHERE id = ? AND estatus = 'I'");
        $stmt->execute(array($campaignId));
        guardLog('campaign-action', "id=$campaignId action=auto-activate reason=eligible-agent-in-window-and-dialable");
        continue;
    }

    if (!$withinWindow) {
        guardLog('campaign-action', "id=$campaignId action=none reason=outside-window");
    } elseif (!$hasDialableContacts) {
        guardLog('campaign-action', "id=$campaignId action=none reason=no-dialable-contacts");
    } elseif (!$available) {
        guardLog('campaign-action', "id=$campaignId action=none reason=no-eligible-agent");
    } else {
        guardLog('campaign-action', "id=$campaignId action=none reason=already-active-or-no-transition");
    }
}

function guardCleanQueueLine($line)
{
    $cleanLine = preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', (string)$line);
    $cleanLine = preg_replace('/\[[0-9;]*m/', '', $cleanLine);
    // Null bytes no output do Asterisk quebram preg_replace com classe [\x00-\x1F].
    $cleanLine = str_replace("\0", '', $cleanLine);
    $cleanLine = preg_replace('/[\x01-\x1F\x7F]/', '', $cleanLine);

    return $cleanLine;
}

function asteriskBin()
{
    static $bin = NULL;
    if (!is_null($bin)) {
        return $bin;
    }

    $candidates = array(ASTERISK_BIN, '/sbin/asterisk', 'asterisk');
    foreach ($candidates as $candidate) {
        if ($candidate === 'asterisk') {
            $bin = $candidate;
            break;
        }
        if (is_executable($candidate)) {
            $bin = $candidate;
            break;
        }
    }
    if (is_null($bin)) {
        $bin = ASTERISK_BIN;
    }

    return $bin;
}

function asteriskQueueShowOutput($queue)
{
    $queue = preg_replace('/[^0-9A-Za-z_\-]/', '', (string)$queue);
    if ($queue === '') {
        return '';
    }

    $cmd = escapeshellarg(asteriskBin()).' -rx '.escapeshellarg('queue show '.$queue).' 2>/dev/null';
    $output = shell_exec($cmd);

    return is_string($output) ? $output : '';
}

function guardQueueHasLoggedMember($queue, &$debug = array())
{
    if (isset($debug['eligible_extensions']) && is_array($debug['eligible_extensions']) && count($debug['eligible_extensions']) > 0) {
        return TRUE;
    }
    if (isset($debug['logged_extensions']) && is_array($debug['logged_extensions']) && count($debug['logged_extensions']) > 0) {
        return TRUE;
    }
    if (isset($debug['active_extensions']) && is_array($debug['active_extensions']) && count($debug['active_extensions']) > 0) {
        return TRUE;
    }

    $snapshot = getQueueActiveMembersSnapshot($queue);
    return count($snapshot['logged_extensions']) > 0 || count($snapshot['active_extensions']) > 0;
}

function hasAvailableAgentInQueue($queue)
{
    $queue = preg_replace('/[^0-9A-Za-z_\-]/', '', $queue);
    if ($queue === '') return FALSE;

    $output = asteriskQueueShowOutput($queue);
    if ($output === '') {
        return FALSE;
    }

    $lines = preg_split("/\r\n|\n|\r/", $output);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (strpos($line, '/') === FALSE) continue;
        if (strpos($line, '(Not in use)') !== FALSE) return TRUE;
        if (strpos($line, '(In use)') !== FALSE) return TRUE;
        if (strpos($line, '(Ringing)') !== FALSE) return TRUE;
        if (strpos($line, '(Ring+Inuse)') !== FALSE) return TRUE;
    }
    return FALSE;
}

function hasPredictiveAgentForQueue($queue, &$debug = array())
{
    $snapshot = getQueueActiveMembersSnapshot($queue);
    $debug['active_extensions'] = array_keys($snapshot['active_extensions']);
    $debug['logged_extensions'] = array_keys($snapshot['logged_extensions']);
    $debug['queue_pending_calls'] = $snapshot['pending_calls'];
    $debug['queue_read_ok'] = $snapshot['ok'] ? 1 : 0;

    $eligibleExtensions = $snapshot['active_extensions'];
    foreach ($snapshot['logged_extensions'] as $ext => $ignored) {
        $eligibleExtensions[$ext] = TRUE;
    }
    $debug['eligible_extensions'] = array_keys($eligibleExtensions);

    // Modo preditivo: fila Asterisk + ECCP (sem pausa). Aceita membro logado na fila
    // mesmo com SIP/WebRTC ainda registrando (Unavailable).
    // Se o CLI falhar (PATH do cron) ou não listar membros, usa ECCP como fonte.
    $oPaloConsola = new PaloSantoConsola();
    $queueAgentState = $oPaloConsola->listarEstadoMonitoreoAgentes();
    $oPaloConsola->desconectarTodo();

    $useEccpOnly = (!$snapshot['ok'] || count($eligibleExtensions) <= 0);
    if ($useEccpOnly) {
        if (!is_array($queueAgentState) || !isset($queueAgentState[$queue]) || !is_array($queueAgentState[$queue])) {
            $debug['source'] = $snapshot['ok']
                ? 'queue-no-logged-in-member'
                : 'queue-cli-failed-eccp-unavailable';
            return FALSE;
        }

        foreach ($queueAgentState[$queue] as $agentChannel => $agentState) {
            if (!is_array($agentState)) continue;
            $isPaused = (
                isset($agentState['pausename']) &&
                !is_null($agentState['pausename']) &&
                trim((string)$agentState['pausename']) !== ''
            );
            if ($isPaused) continue;
            $isOnline = (
                isset($agentState['agentstatus']) &&
                $agentState['agentstatus'] === 'online'
            );
            if (!$isOnline) continue;

            $extension = extractExtensionFromAgentChannel($agentChannel);
            if (is_null($extension) && isset($agentState['agentchannel'])) {
                $extension = extractExtensionFromAgentChannel($agentState['agentchannel']);
            }
            if (!is_null($extension)) {
                $debug['eligible_extensions'][] = $extension;
                $debug['logged_extensions'][] = $extension;
            }
            $debug['source'] = $snapshot['ok']
                ? 'predictive-agent-eccp-only'
                : 'predictive-agent-eccp-cli-fallback';
            return TRUE;
        }

        $debug['source'] = 'queue-no-logged-in-member';
        return FALSE;
    }

    if (!is_array($queueAgentState) || !isset($queueAgentState[$queue]) || !is_array($queueAgentState[$queue])) {
        $debug['source'] = 'queue-active-eccp-unavailable';
        return TRUE;
    }

    $foundEccpMatch = FALSE;
    $foundUnpausedMatch = FALSE;
    $pendingSipOnly = FALSE;

    foreach ($queueAgentState[$queue] as $agentChannel => $agentState) {
        if (!is_array($agentState)) continue;

        $extension = extractExtensionFromAgentChannel($agentChannel);
        if (is_null($extension) && isset($agentState['agentchannel'])) {
            $extension = extractExtensionFromAgentChannel($agentState['agentchannel']);
        }

        $matchesQueue = (
            (!is_null($extension) && isset($eligibleExtensions[$extension])) ||
            (is_null($extension) && count($eligibleExtensions) === 1)
        );
        if (!$matchesQueue) continue;

        $foundEccpMatch = TRUE;
        $isPaused = (
            isset($agentState['pausename']) &&
            !is_null($agentState['pausename']) &&
            trim((string)$agentState['pausename']) !== ''
        );
        if ($isPaused) continue;

        $isOnline = (
            isset($agentState['agentstatus']) &&
            $agentState['agentstatus'] === 'online'
        );
        if (!$isOnline) continue;

        $foundUnpausedMatch = TRUE;
        $pendingSipOnly = (
            !is_null($extension) &&
            isset($snapshot['logged_extensions'][$extension]) &&
            !isset($snapshot['active_extensions'][$extension])
        );
        break;
    }

    if ($foundUnpausedMatch) {
        $debug['source'] = $pendingSipOnly
            ? 'predictive-agent-queue-login-pending-sip'
            : 'predictive-agent-in-queue';
        return TRUE;
    }

    if (!$foundEccpMatch) {
        $debug['source'] = 'queue-active-eccp-no-match';
        return TRUE;
    }

    $debug['source'] = 'queue-active-but-all-paused';
    return FALSE;
}

function hasOnlineAgentForQueue($queue, &$debug = array())
{
    return hasPredictiveAgentForQueue($queue, $debug);
}

function hasEligibleAgentForQueue($queue, &$debug = array())
{
    $snapshot = getQueueAvailabilitySnapshot($queue);
    $freeExtensions = $snapshot['free_extensions'];
    $debug['free_extensions'] = array_keys($freeExtensions);
    $debug['queue_pending_calls'] = $snapshot['pending_calls'];
    $debug['queue_read_ok'] = $snapshot['ok'] ? 1 : 0;

    // Se já existem chamadas aguardando na fila, não deve originar novas.
    if ($snapshot['pending_calls'] > 0) {
        $debug['source'] = 'queue-has-pending-callers';
        return FALSE;
    }

    // Usa visão global ECCP por fila para funcionar também com campanha inativa.
    $oPaloConsola = new PaloSantoConsola();
    $queueAgentState = $oPaloConsola->listarEstadoMonitoreoAgentes();
    $oPaloConsola->desconectarTodo();
    if (!is_array($queueAgentState) || !isset($queueAgentState[$queue]) || !is_array($queueAgentState[$queue])) {
        $debug['source'] = 'eccp-no-queue-state';
        return FALSE;
    }
    $debug['online_extensions'] = array();

    foreach ($queueAgentState[$queue] as $agentChannel => $agentState) {
        if (!is_array($agentState)) continue;
        if (!isset($agentState['agentstatus']) || $agentState['agentstatus'] !== 'online') continue;

        $extension = extractExtensionFromAgentChannel($agentChannel);
        if (is_null($extension) && isset($agentState['agentchannel'])) {
            $extension = extractExtensionFromAgentChannel($agentState['agentchannel']);
        }
        if (!is_null($extension)) $debug['online_extensions'][] = $extension;

        $hasActiveCall = (
            isset($agentState['linkstart']) &&
            !is_null($agentState['linkstart']) &&
            trim((string)$agentState['linkstart']) !== ''
        );
        $isPaused = (
            isset($agentState['pausename']) &&
            !is_null($agentState['pausename']) &&
            trim((string)$agentState['pausename']) !== ''
        );

        // Elegível apenas quando agente está online, sem pausa/chamada e realmente livre na fila.
        if (
            !$hasActiveCall &&
            !$isPaused &&
            !is_null($extension) &&
            isset($freeExtensions[$extension])
        ) {
            $debug['source'] = 'eccp-queue-online-free';
            return TRUE;
        }

        // Fallback: quando há apenas 1 membro livre na fila e 1 agente online livre,
        // alguns formatos de canal impedem mapear extensão com precisão.
        if (
            !$hasActiveCall &&
            !$isPaused &&
            is_null($extension) &&
            count($freeExtensions) === 1
        ) {
            $debug['source'] = 'eccp-queue-online-free-single-fallback';
            return TRUE;
        }

        // Se leitura da fila falhar momentaneamente, usa ECCP como fallback para não travar inativa.
        if (!$snapshot['ok'] && !$hasActiveCall && !$isPaused) {
            $debug['source'] = 'eccp-online-free-queue-read-failed-fallback';
            return TRUE;
        }
    }

    $debug['source'] = (count($freeExtensions) <= 0)
        ? 'no-free-queue-member'
        : 'eccp-queue-no-online-free-agent';
    return FALSE;
}

function getAvailableQueueExtensions($queue)
{
    $queue = preg_replace('/[^0-9A-Za-z_\-]/', '', $queue);
    if ($queue === '') return array();

    $output = asteriskQueueShowOutput($queue);
    if ($output === '') {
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

function getFreeQueueExtensions($queue)
{
    $snapshot = getQueueAvailabilitySnapshot($queue);
    return $snapshot['free_extensions'];
}

function extractExtensionFromQueueMemberLine($cleanLine)
{
    if (preg_match('/(?:Local\/(\d+)@from-queue|(?:PJSIP|SIP|IAX2|Local)\/(\d+)|^\s*(\d+)\s*\()/i', $cleanLine, $matches)) {
        if (isset($matches[1]) && $matches[1] !== '') return $matches[1];
        if (isset($matches[2]) && $matches[2] !== '') return $matches[2];
        if (isset($matches[3]) && $matches[3] !== '') return $matches[3];
    }
    return NULL;
}

function getQueueActiveMembersSnapshot($queue)
{
    $queue = preg_replace('/[^0-9A-Za-z_\-]/', '', $queue);
    if ($queue === '') {
        return array(
            'ok' => FALSE,
            'pending_calls' => 0,
            'active_extensions' => array(),
            'logged_extensions' => array(),
        );
    }

    $output = asteriskQueueShowOutput($queue);
    if (trim($output) === '') {
        return array(
            'ok' => FALSE,
            'pending_calls' => 0,
            'active_extensions' => array(),
            'logged_extensions' => array(),
        );
    }

    $activeExtensions = array();
    $loggedExtensions = array();
    $pendingCalls = 0;
    $lines = preg_split("/\r\n|\n|\r/", $output);
    foreach ($lines as $line) {
        $cleanLine = guardCleanQueueLine($line);

        if (preg_match('/\bhas\s+(\d+)\s+calls?\b/i', $cleanLine, $matches)) {
            $pendingCalls = (int)$matches[1];
        }

        if (stripos($cleanLine, 'dynamic') === FALSE) continue;

        $ext = extractExtensionFromQueueMemberLine($cleanLine);
        if (is_null($ext)) continue;

        $isReady = (
            stripos($cleanLine, 'Not in use') !== FALSE ||
            stripos($cleanLine, 'In use') !== FALSE ||
            stripos($cleanLine, 'in call') !== FALSE ||
            stripos($cleanLine, 'Ringing') !== FALSE ||
            stripos($cleanLine, 'Ring+Inuse') !== FALSE
        );
        $isPendingSip = (
            stripos($cleanLine, 'Unavailable') !== FALSE &&
            stripos($cleanLine, 'login was') !== FALSE
        );
        $isPausedMember = (
            stripos($cleanLine, 'paused:') !== FALSE &&
            stripos($cleanLine, 'login was') !== FALSE
        );

        if ($isReady || $isPausedMember) {
            $activeExtensions[$ext] = TRUE;
            $loggedExtensions[$ext] = TRUE;
        } elseif ($isPendingSip) {
            $loggedExtensions[$ext] = TRUE;
        }
    }

    return array(
        'ok' => TRUE,
        'pending_calls' => $pendingCalls,
        'active_extensions' => $activeExtensions,
        'logged_extensions' => $loggedExtensions,
    );
}

function getQueueAvailabilitySnapshot($queue)
{
    $queue = preg_replace('/[^0-9A-Za-z_\-]/', '', $queue);
    if ($queue === '') {
        return array(
            'ok' => FALSE,
            'pending_calls' => 0,
            'free_extensions' => array(),
        );
    }

    $output = asteriskQueueShowOutput($queue);
    if (trim($output) === '') {
        return array(
            'ok' => FALSE,
            'pending_calls' => 0,
            'free_extensions' => array(),
        );
    }

    $extensions = array();
    $pendingCalls = 0;
    $lines = preg_split("/\r\n|\n|\r/", $output);
    foreach ($lines as $line) {
        $cleanLine = guardCleanQueueLine($line);

        if (preg_match('/\bhas\s+(\d+)\s+calls?\b/i', $cleanLine, $matches)) {
            $pendingCalls = (int)$matches[1];
        }

        // "Not in use" é o único estado considerado livre para nova discagem.
        if (stripos($cleanLine, 'Not in use') === FALSE) continue;

        if (preg_match('/(?:Local\/(\d+)@from-queue|(?:PJSIP|SIP|IAX2|Local)\/(\d+)|^\s*(\d+)\s*\()/i', $cleanLine, $matches)) {
            $ext = '';
            if (isset($matches[1]) && $matches[1] !== '') $ext = $matches[1];
            elseif (isset($matches[2]) && $matches[2] !== '') $ext = $matches[2];
            elseif (isset($matches[3]) && $matches[3] !== '') $ext = $matches[3];
            if ($ext !== '') $extensions[$ext] = TRUE;
        }
    }

    return array(
        'ok' => TRUE,
        'pending_calls' => $pendingCalls,
        'free_extensions' => $extensions,
    );
}

function extractExtensionFromAgentChannel($agentChannel)
{
    if (!is_string($agentChannel)) return NULL;
    if (preg_match('|^\w+/(\d+)$|', trim($agentChannel), $matches)) {
        return $matches[1];
    }
    if (preg_match('/(\d+)$/', trim($agentChannel), $matches)) {
        return $matches[1];
    }
    return NULL;
}

function campaignColumnExists(PDO $pdo, $column)
{
    $stmt = $pdo->prepare("SHOW COLUMNS FROM campaign LIKE ?");
    $stmt->execute(array($column));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) && count($row) > 0;
}

function campaignIsWithinScheduleWindow($campaign)
{
    $today = date('Y-m-d');
    $nowTime = date('H:i:s');

    $dateInit = isset($campaign['datetime_init']) ? $campaign['datetime_init'] : NULL;
    $dateEnd = isset($campaign['datetime_end']) ? $campaign['datetime_end'] : NULL;
    $timeInit = isset($campaign['daytime_init']) ? $campaign['daytime_init'] : NULL;
    $timeEnd = isset($campaign['daytime_end']) ? $campaign['daytime_end'] : NULL;

    if (is_null($dateInit) || is_null($dateEnd) || is_null($timeInit) || is_null($timeEnd)) {
        return FALSE;
    }

    if ($today < $dateInit || $today > $dateEnd) {
        return FALSE;
    }

    // Janela do dia dentro do mesmo dia (padrão do módulo).
    if ($timeInit <= $timeEnd) {
        return ($nowTime >= $timeInit && $nowTime <= $timeEnd);
    }

    // Janela que atravessa meia-noite.
    return ($nowTime >= $timeInit || $nowTime <= $timeEnd);
}

function campaignHasDialableContacts(PDO $pdo, $campaignId, $maxRetries, $retryAfterSeconds)
{
    $retryAfterSeconds = max(0, (int)$retryAfterSeconds);
    $sql = "SELECT COUNT(*) AS n
            FROM calls
            WHERE id_campaign = ?
              AND (
                   status IS NULL OR status = ''
                   OR status IN ('Pending','Placing','Dialing','Ringing','OnQueue','OnHold')
                   OR (
                       status IN ('Failure','NoAnswer','ShortCall','Abandoned')
                       AND IFNULL(retries, 0) < ?
                       AND (
                           ? = 0
                           OR TIMESTAMPDIFF(
                               SECOND,
                               COALESCE(end_time, start_time, fecha_llamada, datetime_originate, '1970-01-01 00:00:00'),
                               NOW()
                           ) >= ?
                       )
                   )
              )";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array($campaignId, (int)$maxRetries, $retryAfterSeconds, $retryAfterSeconds));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) && isset($row['n']) && (int)$row['n'] > 0;
}

function guardLog($tag, $message)
{
    if (!GUARD_DEBUG_LOG_ENABLED) return;
    $line = sprintf("[%s] [%s] %s\n", date('Y-m-d H:i:s'), $tag, $message);
    $ok = error_log($line, 3, GUARD_DEBUG_LOG_FILE);
    if (!$ok) {
        error_log($line, 3, '/var/tmp/campaign_agent_guard.log');
    }
}

