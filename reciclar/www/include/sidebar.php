<?php
$reciclarActivePage = isset($reciclarActivePage) ? (string) $reciclarActivePage : 'dashboard';
$reciclarCampaignId = isset($reciclarCampaignId) ? (int) $reciclarCampaignId : 0;
$reciclarDashboardHref = $reciclarCampaignId > 0
    ? '/reciclar/index.php?id_campaign='.$reciclarCampaignId
    : '/reciclar/index.php';
$reciclarHistoricoHref = $reciclarCampaignId > 0
    ? '/reciclar/historico.php?id_campaign='.$reciclarCampaignId
    : '/reciclar/historico.php';
?>
<aside class="sidebar">
    <div class="sidebar-start">
        <div class="sidebar-head">
            <a href="/" class="logo-wrapper" title="Campanhas">
                <span class="sr-only">Campanhas</span>
                <div class="logo-text">
                    <span class="logo-title">Reciclar</span>
                    <span class="logo-subtitle">Dashboard</span>
                </div>
            </a>
            <button class="sidebar-toggle transparent-btn" title="Menu" type="button">
                <span class="sr-only">Menu</span>
                <span class="icon menu-toggle" aria-hidden="true"></span>
            </button>
        </div>
        <div class="sidebar-body">
            <ul class="sidebar-body-menu">
                <li>
                    <a class="<?=$reciclarActivePage === 'dashboard' ? 'active' : '';?>" href="<?=$reciclarDashboardHref;?>">
                        <span class="icon home" aria-hidden="true"></span>Dashboard
                    </a>
                </li>
                <li>
                    <a class="<?=$reciclarActivePage === 'historico' ? 'active' : '';?>" href="<?=$reciclarHistoricoHref;?>">
                        <span class="icon time-circle" aria-hidden="true"></span>Histórico
                    </a>
                </li>
                <li>
                    <a href="/index.php?menu=campaign_out"><span class="icon category" aria-hidden="true"></span>Campanhas</a>
                </li>
            </ul>
        </div>
    </div>
</aside>
