<!DOCTYPE html>
<html lang="pt">

<head>
  <meta charset="UTF-8">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title> Reciclar | Dashboard </title>
  <!-- Favicon -->
  <link rel="shortcut icon" href="./img/svg/logo.svg" type="image/x-icon">
  <!-- Custom styles -->
  <link rel="stylesheet" href="./css/style.min.css">
  <link rel="stylesheet" href="./css/style-custom.css">
</head>

<body>
<?php
session_name('issabelSession');
session_start();

if (!isset($_SESSION['issabel_user'])) {
        http_response_code(403);
        header('Location: /index.php');
        die();
}

include "include/conexao.php";
require_once dirname(__DIR__).'/libs/paloSantoDB.class.php';
require_once dirname(__DIR__).'/modules/campaign_out/libs/paloSantoCallDisposition.class.php';

$id = $_GET['id_campaign'];

function normalizeStatusKey($status)
{
  $statusValue = strtolower(trim((string) $status));
  $answeredStatuses = array('success', 'answer', 'answered');

  if (in_array($statusValue, $answeredStatuses, true)) {
    return 'Success';
  }

  return (string) $status;
}

function isAnsweredStatus($status)
{
  return normalizeStatusKey($status) === 'Success';
}

$statusLabels = array(
  'Success' => 'Sucesso',
  'Failure' => 'Falha',
  'ShortCall' => 'Chamada Curta',
  'Abandoned' => 'Abandonada',
  'NoAnswer' => 'Nao Atendida',
);
$statusCssClass = array(
  'Success' => 'badge-success',
  'Failure' => 'badge-active falha',
  'ShortCall' => 'badge-active curta',
  'Abandoned' => 'badge-active abandonadas',
  'NoAnswer' => 'badge-active',
);
$status = array_fill_keys(array_keys($statusLabels), 0);
$statusRows = array();
try {
$pdo = Banco::conectar();
$tabular = null;

if(isset($_GET['reciclar'])){
  $tabular = filter_input(INPUT_GET, 'reciclar', FILTER_UNSAFE_RAW);
  $tabular = is_string($tabular) ? trim($tabular) : '';
  if ($tabular === '') {
    $tabular = null;
  }
}

if($tabular !== null && !isAnsweredStatus($tabular)){
  $dt = [
    'status' => NULL,
    'uniqueid' => NULL,
    'fecha_llamada' => NULL,
    'start_time' => NULL,
    'end_time' => NULL,
    'retries' => 0,
    'duration' => NULL,
    'id_agent' => NULL,
    'transfer' => NULL,
    'datetime_entry_queue' => NULL,
    'duration_wait' => NULL,
    'dnc' => 0,
    'date_init' => NULL,
    'date_end' => NULL,
    'time_init' => NULL,
    'time_end' => NULL,
    'agent' => NULL,
    'failure_cause' => NULL,
    'failure_cause_txt' => NULL,
    'datetime_originate' => NULL,
    'trunk' => NULL,
    'scheduled' => 0,
    'id_campaign' => filter_var($id, FILTER_SANITIZE_NUMBER_INT),
    'tabular' => $tabular
];


  $query = "UPDATE calls 
  SET status=:status, uniqueid=:uniqueid, fecha_llamada=:fecha_llamada, start_time=:start_time, end_time=:end_time, retries=:retries,
  duration=:duration,id_agent=:id_agent, transfer=:transfer, datetime_entry_queue=:datetime_entry_queue, duration_wait=:duration_wait,dnc=:dnc,date_init=:date_init,
  date_end=:date_end, time_init=:time_init,time_end=:time_end,agent=:agent,failure_cause=:failure_cause,failure_cause_txt=:failure_cause_txt,datetime_originate=:datetime_originate,
  trunk=:trunk,scheduled=:scheduled 
  WHERE id_campaign = :id_campaign AND status like :tabular";
 
  $result = $pdo->prepare($query);
  $result->execute($dt);


}

$dispositionRows = array();
$recycleDispositionMsg = '';
if (isset($_GET['reciclar_disp']) && is_string($_GET['reciclar_disp'])) {
    $dispCode = trim($_GET['reciclar_disp']);
    if ($dispCode !== '') {
        $paloDb = new paloDB(Banco::dsnPalo());
        $dispSvc = new paloSantoCallDisposition($paloDb);
        $dispSvc->ensureSchema();
        $affected = $dispSvc->recycleByDispositions((int)$id, array($dispCode));
        if ($affected === false) {
            $recycleDispositionMsg = 'Erro ao reciclar: '.$dispSvc->errMsg;
        } else {
            $recycleDispositionMsg = $affected.' contato(s) reciclado(s) para a disposição selecionada.';
        }
    }
}

//Dados da campanha
$stmtCampaign = $pdo->prepare("SELECT name, estatus FROM campaign WHERE id = :id LIMIT 1");
$stmtCampaign->execute(array('id' => (int) $id));
$st = $stmtCampaign->fetchAll();
$estatus = 'indisponível';
foreach($st as $lin);
$name = $lin['name'];
$estatus = $lin['estatus'];

//Total de números no Mailing
$stmtTotal = $pdo->prepare("SELECT COUNT(id) as total FROM calls WHERE id_campaign = :id_campaign");
$stmtTotal->execute(array('id_campaign' => (int) $id));
$stm = $stmtTotal->fetchAll();
$total = $stm[0]['total'];

//Total de chamadas executadas
$stmt = $pdo->prepare("SELECT COUNT(id) as total FROM calls WHERE id_campaign = :id_campaign AND retries > 0");
$stmt->execute(array('id_campaign' => (int) $id));
$stmt = $stmt->fetchAll();
$total_exec = $stmt[0]['total'];

//Total de chamadas a executar (exclui bloqueados por DNC)
$stmt1 = $pdo->prepare(
    "SELECT COUNT(id) AS total FROM calls
     WHERE id_campaign = :id_campaign
       AND dnc = 0
       AND retries = 0
       AND (status IS NULL OR status = '')"
);
$stmt1->execute(array('id_campaign' => (int) $id));
$stmt1 = $stmt1->fetchAll();
$total_aexec = $stmt1[0]['total'];

$stmtStatus = $pdo->prepare("SELECT COUNT(id) as total, status FROM calls WHERE id_campaign = :id_campaign GROUP BY status");
$stmtStatus->execute(array('id_campaign' => (int) $id));
$data = $stmtStatus->fetchAll();
foreach($data as $l){
  $currentStatus = (string) $l['status'];
  $normalizedStatus = normalizeStatusKey($currentStatus);
  $currentTotal = (int) $l['total'];

  if (array_key_exists($normalizedStatus, $status)) {
    $status[$normalizedStatus] += $currentTotal;
  }

  if ($currentStatus === '') {
    continue;
  }

  $statusRows[] = array(
    'key' => $currentStatus,
    'total' => $currentTotal,
    'label' => array_key_exists($normalizedStatus, $statusLabels) ? $statusLabels[$normalizedStatus] : $currentStatus,
    'cssClass' => array_key_exists($normalizedStatus, $statusCssClass) ? $statusCssClass[$normalizedStatus] : 'badge-active',
    'isAnswered' => isAnsweredStatus($currentStatus),
  );
}

$paloDbList = new paloDB(Banco::dsnPalo());
$dispListSvc = new paloSantoCallDisposition($paloDbList);
$dispListSvc->ensureSchema();
$dispositionRows = $dispListSvc->countByDisposition((int)$id);
$total_dnc = $dispListSvc->countDncContacts((int)$id);

?>
<?php
$reciclarActivePage = 'dashboard';
$reciclarCampaignId = (int) $id;
?>
  <div class="layer"></div>
<!-- ! Body -->
<div class="page-flex">
  <!-- ! Sidebar -->
  <?php include 'include/sidebar.php'; ?>
  <div class="main-wrapper">
    <!-- ! Main nav -->
    <nav class="main-nav--bg">
  <div class="container main-nav">
    <div class="main-nav-start">
      <div class="search-wrapper dpnone">
        <i data-feather="search" aria-hidden="true"></i>
        <input type="text" placeholder="Enter keywords ..." required>
      </div>
    </div>
    <div class="main-nav-end">
      <button class="sidebar-toggle transparent-btn" title="Menu" type="button">
        <span class="sr-only">Menu</span>
        <span class="icon menu-toggle--gray" aria-hidden="true"></span>
      </button>
      <div class="lang-switcher-wrapper dpnone">
        <button class="lang-switcher transparent-btn" type="button">
          PT
          <i data-feather="chevron-down" aria-hidden="true"></i>
        </button>
        <ul class="lang-menu dropdown">
          <li><a href="##">English</a></li>
          <li><a href="##">French</a></li>
          <li><a href="##">Uzbek</a></li>
        </ul>
      </div>
      <button class="theme-switcher gray-circle-btn dpnone" type="button" title="Switch theme">
        <span class="sr-only">Switch theme</span>
        <i class="sun-icon" data-feather="sun" aria-hidden="true"></i>
        <i class="moon-icon" data-feather="moon" aria-hidden="true"></i>
      </button>
      <div class="notification-wrapper dpnone">
        <button class="gray-circle-btn dropdown-btn" title="To messages" type="button">
          <span class="sr-only">To messages</span>
          <span class="icon notification active" aria-hidden="true"></span>
        </button>
        <ul class="users-item-dropdown notification-dropdown dropdown">
          <li>
            <a href="##">
              <div class="notification-dropdown-icon info">
                <i data-feather="check"></i>
              </div>
              <div class="notification-dropdown-text">
                <span class="notification-dropdown__title">System just updated</span>
                <span class="notification-dropdown__subtitle">The system has been successfully upgraded. Read more
                  here.</span>
              </div>
            </a>
          </li>
          <li>
            <a href="##">
              <div class="notification-dropdown-icon danger">
                <i data-feather="info" aria-hidden="true"></i>
              </div>
              <div class="notification-dropdown-text">
                <span class="notification-dropdown__title">The cache is full!</span>
                <span class="notification-dropdown__subtitle">Unnecessary caches take up a lot of memory space and
                  interfere ...</span>
              </div>
            </a>
          </li>
          <li>
            <a href="##">
              <div class="notification-dropdown-icon info">
                <i data-feather="check" aria-hidden="true"></i>
              </div>
              <div class="notification-dropdown-text">
                <span class="notification-dropdown__title">New Subscriber here!</span>
                <span class="notification-dropdown__subtitle">A new subscriber has subscribed.</span>
              </div>
            </a>
          </li>
          <li>
            <a class="link-to-page" href="##">Go to Notifications page</a>
          </li>
        </ul>
      </div>
      <div class="nav-user-wrapper dpnone">
        <button href="##" class="nav-user-btn dropdown-btn" title="My profile" type="button">
          <span class="sr-only">My profile</span>
          <span class="nav-user-img">
            <picture><source srcset="./img/avatar/avatar-illustrated-02.webp" type="image/webp"><img src="./img/avatar/avatar-illustrated-02.png" alt="User name"></picture>
          </span>
        </button>
        <ul class="users-item-dropdown nav-user-dropdown dropdown">
          <li><a href="##">
              <i data-feather="user" aria-hidden="true"></i>
              <span>Profile</span>
            </a></li>
          <li><a href="##">
              <i data-feather="settings" aria-hidden="true"></i>
              <span>Account settings</span>
            </a></li>
          <li><a class="danger" href="##">
              <i data-feather="log-out" aria-hidden="true"></i>
              <span>Log out</span>
            </a></li>
        </ul>
      </div>
    </div>
  </div>
</nav>
    <!-- ! Main -->
    <main class="main users chart-page" id="skip-target">
      <div class="container">
        <div class="statuscamp main-title">
          <h2 class="main-title">Campanha: <span class="subtitle"> <?=$name;?> </span></h2>
          <h2 class="main-title">Estado: <span class="subtitle"><?php
              switch ($estatus) {
                case I:
                  echo 'Inativo';
                  break;
                case T:
                  echo 'Final';
                  break;
                case A:
                  echo 'Ativo';
                  break;
                default:
                  break;
              }
          ?></span></h2>
        </div>
        <div class="row stat-cards">
          <div class="col-md-6 col-xl-3">
            <article class="stat-cards-item">
              <div class="stat-cards-icon primary">
                <i data-feather="user-check" aria-hidden="true"></i>
              </div>
              <div class="stat-cards-info2">
                <p class="stat-cards-info__num"><?=$total;?></p>
                <p class="stat-cards-info__title">Total Mailing</p>
                <p class="stat-cards-info__progress">
                  <span class="stat-cards-info__profit info">
                    <i data-feather="trending-up" aria-hidden="true"></i>100%
                  </span>
                </p>
              </div>
            </article>
          </div>
          <div class="col-md-6 col-xl-3">
            <article class="stat-cards-item">
              <div class="stat-cards-icon success">
                <i data-feather="check" aria-hidden="true"></i>
              </div>
              <div class="stat-cards-info">
                <p class="stat-cards-info__num"><?=$total_exec;?></p>
                <p class="stat-cards-info__title">Total Executado</p>
                <p class="stat-cards-info__progress">
                  <span class="stat-cards-info__profit success">
                    <i data-feather="bar-chart" aria-hidden="true"></i>
                    <?php
                      if($total_exec > 0){
                        $pc = (100 * $total_exec)/$total;
                        echo number_format($pc, 2, '.', '').'%';
                      }else{
                        echo '0.00%';
                      }
                    ?>
                  </span>
                </p>
              </div>
            </article>
          </div>
          <div class="col-md-6 col-xl-3">
            <article class="stat-cards-item">
              <div class="stat-cards-icon warning">
                <i data-feather="loader" aria-hidden="true"></i>
              </div>
              <div class="stat-cards-info">
                <p class="stat-cards-info__num"><?=$total_aexec;?></p>
                <p class="stat-cards-info__title">Total a Executar</p>
                <p class="stat-cards-info__progress">
                  <span class="stat-cards-info__profit warning">
                    <i data-feather="bar-chart-2" aria-hidden="true"></i>
                    <?php
                      if($total_aexec > 0){
                        $pc2 = (100 * $total_aexec)/$total;
                        echo number_format($pc2, 2, '.', '').'%';
                      }else{
                        echo '0.00%';
                      }
                    ?>
                  </span>
                </p>
              </div>
            </article>
          </div>
          <div class="col-md-6 col-xl-3">
            <article class="stat-cards-item">
              <div class="stat-cards-icon success">
                <i data-feather="phone-outgoing" aria-hidden="true"></i>
              </div>
              <div class="stat-cards-info">
                <p class="stat-cards-info__num"><?=$status['Success'];?></p>
                <p class="stat-cards-info__title">Total Sucesso</p>
                <p class="stat-cards-info__progress">
                  <span class="stat-cards-info__profit success">
                    <i data-feather="trending-up" aria-hidden="true"></i>
                    <?php
                      if($status['Success'] > 0){
                        $pc3 = (100 * $status['Success'])/$total;
                        echo number_format($pc3, 2, '.', '').'%';
                      }else{
                        echo '0.00%';
                      }
                    ?>
                  </span>
                </p>
              </div>
            </article>
          </div>
        </div>
        <?php if ($total_dnc > 0): ?>
        <div class="row stat-cards reciclar-dnc-banner-row">
          <div class="col-md-6 col-xl-3">
            <article class="stat-cards-item">
              <div class="stat-cards-icon danger">
                <i data-feather="phone-off" aria-hidden="true"></i>
              </div>
              <div class="stat-cards-info">
                <p class="stat-cards-info__num"><?=$total_dnc;?></p>
                <p class="stat-cards-info__title">Bloqueados (Não Ligar)</p>
                <p class="stat-cards-info__progress">
                  <span class="stat-cards-info__profit danger">
                    <i data-feather="slash" aria-hidden="true"></i>
                    <?php
                      $pcDnc = (100 * $total_dnc) / $total;
                      echo number_format($pcDnc, 2, '.', '').'%';
                    ?>
                  </span>
                </p>
              </div>
            </article>
          </div>
          <div class="col-md-6 col-xl-9">
            <article class="stat-cards-item reciclar-dnc-notice-panel">
              <div class="reciclar-dnc-notice__content">
                <p class="reciclar-dnc-notice__title">Lista Não Ligar (DNC)</p>
                <p class="reciclar-dnc-notice__text">
                  <strong><?=$total_dnc;?></strong>
                  <?= $total_dnc === 1 ? 'número não foi discado' : 'números não foram discados'; ?>.
                  Esses contatos estão bloqueados para campanhas — pediram para não receber chamadas ou foram incluídos manualmente na lista.
                </p>
                <a href="/index.php?menu=dont_call_list" class="reciclar-dnc-notice__action">
                  Gerenciar lista Não Ligar
                  <i data-feather="external-link" aria-hidden="true"></i>
                </a>
              </div>
            </article>
          </div>
        </div>
        <?php endif; ?>
        <?php if ($recycleDispositionMsg !== ''): ?>
        <div class="row"><div class="col-lg-12"><p><strong><?=htmlspecialchars($recycleDispositionMsg);?></strong></p></div></div>
        <?php endif; ?>
        <div class="row">
          <div class="col-lg-12">
            <h3 class="main-title">Reciclar por classificação do agente</h3>
            <div class="users-table table-wrapper" style="margin-bottom:24px;">
              <table class="posts-table">
                <thead>
                  <tr class="users-table-info">
                    <th>Classificação</th>
                    <th>Total</th>
                    <th>Ações</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (count($dispositionRows) === 0 && $total_dnc === 0): ?>
                  <tr><td colspan="3">Nenhuma classificação registrada ainda.</td></tr>
                  <?php else: ?>
                  <?php foreach($dispositionRows as $dispRow): ?>
                  <tr>
                    <td><?=htmlspecialchars($dispRow['label']);?></td>
                    <td><?=$dispRow['total'];?></td>
                    <td>
                      <a href="/reciclar/listagem.php?id_campaign=<?=$id?>&tipo=disposicao&filtro=<?=urlencode($dispRow['code']);?>" title="Ver números desta classificação">
                        <i data-feather="eye" aria-hidden="true"></i>
                      </a>
                      <a href="/reciclar/listagem.php?id_campaign=<?=$id?>&tipo=disposicao&filtro=<?=urlencode($dispRow['code']);?>&period=all&export=csv" title="Exportar CSV">
                        <i data-feather="download" aria-hidden="true"></i>
                      </a>
                      <a href="/reciclar/index.php?id_campaign=<?=$id?>&reciclar_disp=<?=urlencode($dispRow['code']);?>" title="Reciclar contatos com esta classificação">
                        <i data-feather="refresh-cw" aria-hidden="true"></i>
                      </a>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                  <?php if ($total_dnc > 0): ?>
                  <tr class="reciclar-dnc-row">
                    <td>
                      <span class="badge-active dnc">Não deseja receber chamadas (DNC)</span>
                    </td>
                    <td><?=$total_dnc;?></td>
                    <td>
                      <a href="/reciclar/listagem.php?id_campaign=<?=$id?>&tipo=dnc&filtro=dnc" title="Ver números bloqueados">
                        <i data-feather="eye" aria-hidden="true"></i>
                      </a>
                      <a href="/reciclar/listagem.php?id_campaign=<?=$id?>&tipo=dnc&filtro=dnc&period=all&export=csv" title="Exportar CSV">
                        <i data-feather="download" aria-hidden="true"></i>
                      </a>
                      <a href="/index.php?menu=dont_call_list" title="Gerenciar lista Não Ligar">
                        <i data-feather="settings" aria-hidden="true"></i>
                      </a>
                    </td>
                  </tr>
                  <?php endif; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
            <h3 class="main-title">Reciclar por status técnico do discador</h3>
            <div class="users-table table-wrapper">
              <table class="posts-table">
                <thead>
                  <tr class="users-table-info">
                    <th>
                      <label class="users-table__checkbox ms-20">
                        <input type="checkbox" class="check-all">Status
                      </label>
                    </th>
                    <th>Total</th>
                    <th>Ações</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach($statusRows as $statusRow): ?>
                  <tr>
                    <td>
                      <label class="users-table__checkbox">
                        <input type="checkbox" class="check">
                        <span class="<?=$statusRow['cssClass'];?>"><?=htmlspecialchars($statusRow['label']);?></span>
                      </label>
                    </td>
                    <td><?=$statusRow['total'];?></td>
                    <td>
                      <div class="orange">
                        <a href="/reciclar/listagem.php?id_campaign=<?=$id?>&tipo=status&filtro=<?=urlencode($statusRow['key']);?>" title="Ver números deste status">
                          <i data-feather="eye" aria-hidden="true"></i>
                        </a>
                        <a href="/reciclar/listagem.php?id_campaign=<?=$id?>&tipo=status&filtro=<?=urlencode($statusRow['key']);?>&period=all&export=csv" title="Exportar CSV">
                          <i data-feather="download" aria-hidden="true"></i>
                        </a>
                        <?php if (!$statusRow['isAnswered']): ?>
                        <a href="/reciclar/index.php?id_campaign=<?=$id?>&reciclar=<?=urlencode($statusRow['key']);?>" title="Reciclar contatos com este status">
                          <i data-feather="refresh-cw" aria-hidden="true"></i>
                        </a>
                        <?php endif; ?>
                      </div>
                    </td>
                  </tr>
                  <?php endforeach; ?>

                </tbody>
              </table>
            </div>
          </div>

        </div>
      </div>
    </main>
    <!-- ! Footer -->
    <footer class="footer">
  <div class="container footer--flex">
    <div class="footer-start">
      <p>2021 © Reciclar Dashboard</p>
    </div>

  </div>
</footer>
  </div>
</div>
<!-- Chart library -->
<script src="./plugins/chart.min.js"></script>
<!-- Icons library -->
<script src="plugins/feather.min.js"></script>
<!-- Custom scripts -->
<script src="js/script.js"></script>
<?php
Banco::desconectar();
} catch (\Throwable $th) {
  throw $th;
}
?>
</body>

</html>