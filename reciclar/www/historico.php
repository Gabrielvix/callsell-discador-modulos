<!DOCTYPE html>
<html lang="pt">

<head>
  <meta charset="UTF-8">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Reciclar | Histórico</title>
  <link rel="shortcut icon" href="./img/svg/logo.svg" type="image/x-icon">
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

include 'include/conexao.php';
include 'include/historico_metrics.php';
require_once dirname(__DIR__).'/libs/paloSantoDB.class.php';
require_once dirname(__DIR__).'/modules/campaign_out/libs/paloSantoCallDisposition.class.php';

$campaignId = isset($_GET['id_campaign']) ? (int) $_GET['id_campaign'] : 0;
$period = reciclarHistoricoNormalizePeriod(isset($_GET['period']) ? $_GET['period'] : 'all');

if ($campaignId <= 0) {
    http_response_code(400);
    die('Campanha inválida.');
}

try {
    $pdo = Banco::conectar();

    $stmtCampaign = $pdo->prepare('SELECT name, estatus FROM campaign WHERE id = :id LIMIT 1');
    $stmtCampaign->execute(array('id' => $campaignId));
    $campaignRow = $stmtCampaign->fetch(PDO::FETCH_ASSOC);
    if (!$campaignRow) {
        http_response_code(404);
        die('Campanha não encontrada.');
    }

    $campaignName = $campaignRow['name'];

    $paloDb = new paloDB(Banco::dsnPalo());
    $dispSvc = new paloSantoCallDisposition($paloDb);
    $dispSvc->ensureSchema();

    $dispositionLabels = array();
    foreach ($dispSvc->listDispositions(false) as $disposition) {
        $dispositionLabels[$disposition['code']] = $disposition['label_pt'];
    }

    $callsByDay = reciclarHistoricoFetchCallsByWeekday($pdo, $campaignId, $period);
    $salesByDay = reciclarHistoricoFetchSalesByWeekday($pdo, $campaignId, $period);
    $summary = reciclarHistoricoBuildSummary($callsByDay, $salesByDay);
    $dispositionData = reciclarHistoricoFetchDispositionsByWeekday($pdo, $campaignId, $period);

    $weekdayLabels = reciclarWeekdayLabels();
    $weekdayLabelsFull = reciclarWeekdayLabelsFull();
    $periodOptions = reciclarHistoricoPeriodOptions();
    $salesCodes = reciclarSalesDispositionCodes();

    $chartLabels = array_values($weekdayLabels);
    $chartCalls = array();
    $chartAnswered = array();
    $chartSales = array();
  foreach (array_keys($weekdayLabels) as $dow) {
        $chartCalls[] = $summary['days'][$dow]['total_calls'];
        $chartAnswered[] = $summary['days'][$dow]['answered'];
        $chartSales[] = $summary['days'][$dow]['sales'];
    }

    $reciclarActivePage = 'historico';
    $reciclarCampaignId = $campaignId;
?>
  <div class="layer"></div>
  <div class="page-flex">
    <?php include 'include/sidebar.php'; ?>
    <div class="main-wrapper">
      <nav class="main-nav--bg">
        <div class="container main-nav">
          <div class="main-nav-start"></div>
          <div class="main-nav-end">
            <button class="sidebar-toggle transparent-btn" title="Menu" type="button">
              <span class="sr-only">Menu</span>
              <span class="icon menu-toggle--gray" aria-hidden="true"></span>
            </button>
          </div>
        </div>
      </nav>

      <main class="main users chart-page" id="skip-target">
        <div class="container">
          <div class="statuscamp main-title reciclar-historico-header">
            <div>
              <h2 class="main-title">Campanha: <span class="subtitle"><?=htmlspecialchars($campaignName);?></span></h2>
              <p class="reciclar-historico-subtitle">Comparativo de ligações e classificações por dia da semana</p>
            </div>
            <form class="reciclar-historico-filter" method="get" action="historico.php">
              <input type="hidden" name="id_campaign" value="<?=$campaignId;?>">
              <label for="period">Período</label>
              <select id="period" name="period" onchange="this.form.submit()">
                <?php foreach ($periodOptions as $value => $label): ?>
                <option value="<?=htmlspecialchars($value);?>" <?=$period === $value ? 'selected' : '';?>>
                  <?=htmlspecialchars($label);?>
                </option>
                <?php endforeach; ?>
              </select>
            </form>
          </div>

          <div class="row stat-cards reciclar-historico-summary">
            <div class="col-md-6 col-xl-3">
              <article class="stat-cards-item">
                <div class="stat-cards-icon primary">
                  <i data-feather="phone-outgoing" aria-hidden="true"></i>
                </div>
                <div class="stat-cards-info">
                  <p class="stat-cards-info__num"><?=$summary['total_calls'];?></p>
                  <p class="stat-cards-info__title">Ligações executadas</p>
                </div>
              </article>
            </div>
            <div class="col-md-6 col-xl-3">
              <article class="stat-cards-item">
                <div class="stat-cards-icon success">
                  <i data-feather="phone-call" aria-hidden="true"></i>
                </div>
                <div class="stat-cards-info">
                  <p class="stat-cards-info__num"><?=$summary['total_answered'];?></p>
                  <p class="stat-cards-info__title">Atendidas</p>
                </div>
              </article>
            </div>
            <div class="col-md-6 col-xl-3">
              <article class="stat-cards-item">
                <div class="stat-cards-icon warning">
                  <i data-feather="tag" aria-hidden="true"></i>
                </div>
                <div class="stat-cards-info">
                  <p class="stat-cards-info__num"><?=$summary['total_sales'];?></p>
                  <p class="stat-cards-info__title">Oportunidades de venda</p>
                  <p class="reciclar-historico-hint">Interesse, qualificado, cliente vivo e agendado</p>
                </div>
              </article>
            </div>
            <div class="col-md-6 col-xl-3">
              <article class="stat-cards-item">
                <div class="stat-cards-icon success">
                  <i data-feather="trending-up" aria-hidden="true"></i>
                </div>
                <div class="stat-cards-info">
                  <p class="stat-cards-info__num">
                    <?php
                      if ($summary['best_sales_day'] !== null && $summary['days'][$summary['best_sales_day']]['sales'] > 0) {
                          echo htmlspecialchars($weekdayLabels[$summary['best_sales_day']]);
                      } else {
                          echo '—';
                      }
                    ?>
                  </p>
                  <p class="stat-cards-info__title">Melhor dia (vendas)</p>
                </div>
              </article>
            </div>
          </div>

          <?php if ($summary['total_calls'] === 0): ?>
          <div class="reciclar-historico-empty">
            <p>Não há ligações executadas no período selecionado para montar o comparativo.</p>
            <a href="/reciclar/index.php?id_campaign=<?=$campaignId;?>">Voltar ao dashboard</a>
          </div>
          <?php else: ?>

          <div class="row">
            <div class="col-lg-12">
              <div class="reciclar-historico-chart-card">
                <h3 class="main-title">Comparativo visual por dia</h3>
                <div class="reciclar-historico-chart-wrap">
                  <canvas id="historicoWeekdayChart" height="110"></canvas>
                </div>
              </div>
            </div>
          </div>

          <div class="row">
            <div class="col-lg-12">
              <h3 class="main-title">Resumo por dia da semana</h3>
              <div class="users-table table-wrapper reciclar-historico-table-wrap">
                <table class="posts-table reciclar-historico-table">
                  <thead>
                    <tr class="users-table-info">
                      <th>Dia</th>
                      <th>Ligações</th>
                      <th>Atendidas</th>
                      <th>Taxa atendimento</th>
                      <th>Classificadas</th>
                      <th>Oportunidades</th>
                      <th>Conversão</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($weekdayLabelsFull as $dow => $label): ?>
                    <?php
                      $day = $summary['days'][$dow];
                      $isBestSales = $summary['best_sales_day'] === $dow && $day['sales'] > 0;
                      $isBestConversion = $summary['best_conversion_day'] === $dow && $day['answered'] > 0;
                      $rowClass = '';
                      if ($isBestSales) {
                          $rowClass = 'reciclar-historico-best-sales';
                      } elseif ($isBestConversion) {
                          $rowClass = 'reciclar-historico-best-conversion';
                      }
                    ?>
                    <tr class="<?=$rowClass;?>">
                      <td>
                        <strong><?=htmlspecialchars($label);?></strong>
                        <?php if ($isBestSales): ?>
                        <span class="reciclar-historico-badge reciclar-historico-badge--sales">Melhor em vendas</span>
                        <?php elseif ($isBestConversion): ?>
                        <span class="reciclar-historico-badge reciclar-historico-badge--conversion">Melhor conversão</span>
                        <?php endif; ?>
                      </td>
                      <td><?=$day['total_calls'];?></td>
                      <td><?=$day['answered'];?></td>
                      <td><?=number_format($day['success_rate'], 1, ',', '');?>%</td>
                      <td><?=$day['classified'];?></td>
                      <td><?=$day['sales'];?></td>
                      <td><?=number_format($day['conversion_rate'], 1, ',', '');?>%</td>
                    </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>

          <?php if (count($dispositionData['matrix']) > 0): ?>
          <div class="row">
            <div class="col-lg-12">
              <h3 class="main-title">Classificações por dia da semana</h3>
              <div class="users-table table-wrapper reciclar-historico-table-wrap">
                <table class="posts-table reciclar-historico-matrix">
                  <thead>
                    <tr class="users-table-info">
                      <th>Classificação</th>
                      <?php foreach ($weekdayLabels as $label): ?>
                      <th><?=htmlspecialchars($label);?></th>
                      <?php endforeach; ?>
                      <th>Total</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($dispositionData['totals'] as $code => $codeTotal): ?>
                    <?php
                      $label = isset($dispositionLabels[$code]) ? $dispositionLabels[$code] : $code;
                      $isSalesCode = in_array($code, $salesCodes, true);
                    ?>
                    <tr class="<?=$isSalesCode ? 'reciclar-historico-sales-row' : '';?>">
                      <td><?=htmlspecialchars($label);?></td>
                      <?php foreach (array_keys($weekdayLabels) as $dow): ?>
                      <?php $value = $dispositionData['matrix'][$code][$dow]; ?>
                      <td class="<?=$value > 0 ? 'reciclar-historico-cell--active' : 'reciclar-historico-cell--empty';?>">
                        <?=$value > 0 ? $value : '—';?>
                      </td>
                      <?php endforeach; ?>
                      <td><strong><?=$codeTotal;?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
          <?php endif; ?>

          <?php endif; ?>
        </div>
      </main>

      <footer class="footer">
        <div class="container footer--flex">
          <div class="footer-start">
            <p>2021 © Reciclar Dashboard</p>
          </div>
        </div>
      </footer>
    </div>
  </div>

  <script src="./plugins/chart.min.js"></script>
  <script src="plugins/feather.min.js"></script>
  <script src="js/script.js"></script>
  <script>
    (function () {
      var canvas = document.getElementById('historicoWeekdayChart');
      if (!canvas || typeof Chart === 'undefined') {
        return;
      }

      new Chart(canvas.getContext('2d'), {
        type: 'bar',
        data: {
          labels: <?=json_encode($chartLabels, JSON_UNESCAPED_UNICODE);?>,
          datasets: [
            {
              label: 'Ligações',
              data: <?=json_encode($chartCalls);?>,
              backgroundColor: 'rgba(47, 73, 209, 0.75)',
              borderRadius: 6,
              maxBarThickness: 42
            },
            {
              label: 'Atendidas',
              data: <?=json_encode($chartAnswered);?>,
              backgroundColor: 'rgba(34, 160, 107, 0.75)',
              borderRadius: 6,
              maxBarThickness: 42
            },
            {
              label: 'Oportunidades',
              data: <?=json_encode($chartSales);?>,
              backgroundColor: 'rgba(255, 182, 72, 0.85)',
              borderRadius: 6,
              maxBarThickness: 42
            }
          ]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: {
              position: 'bottom'
            }
          },
          scales: {
            y: {
              beginAtZero: true,
              ticks: {
                precision: 0
              }
            }
          }
        }
      });
    })();
  </script>
<?php
    Banco::desconectar();
} catch (Throwable $th) {
    throw $th;
}
?>
</body>
</html>
