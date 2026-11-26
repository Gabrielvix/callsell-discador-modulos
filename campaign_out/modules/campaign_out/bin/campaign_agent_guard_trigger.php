<?php

/**
 * Dispara o campaign_agent_guard em background após login do agente.
 * Reativa campanhas pausadas sem esperar o próximo ciclo do cron.
 */
function campaignAgentGuardOnAgentLogin()
{
    $script = '/var/www/html/modules/campaign_out/bin/campaign_agent_guard.php';
    if (!is_readable($script)) {
        return;
    }

    foreach (array(0, 5, 15, 30, 60) as $delaySeconds) {
        campaignAgentGuardTrigger($script, $delaySeconds);
    }
}

function campaignAgentGuardTrigger($script, $delaySeconds = 0)
{
    $delaySeconds = max(0, (int)$delaySeconds);
    $cmd = ($delaySeconds > 0 ? 'sleep '.$delaySeconds.'; ' : '')
        .'/usr/bin/php '.escapeshellarg($script);

    @exec('nohup bash -c '.escapeshellarg($cmd).' >/dev/null 2>&1 &');
}
