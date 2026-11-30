<?php
session_name('issabelSession');
session_start();

if (!isset($_SESSION['issabel_user'])) {
    http_response_code(403);
    header('Location: /index.php');
    die();
}

include 'include/conexao.php';
include 'include/listagem_filters.php';
require_once dirname(__DIR__).'/libs/paloSantoDB.class.php';
require_once dirname(__DIR__).'/modules/campaign_out/libs/paloSantoCallDisposition.class.php';

function reciclarNormalizeStatusKey($status)
{
    $statusValue = strtolower(trim((string) $status));
    $answeredStatuses = array('success', 'answer', 'answered');

    if (in_array($statusValue, $answeredStatuses, true)) {
        return 'Success';
    }

    return (string) $status;
}

function reciclarStatusLabel($status)
{
    $labels = array(
        'Success' => 'Sucesso',
        'Failure' => 'Falha',
        'ShortCall' => 'Chamada Curta',
        'Abandoned' => 'Abandonada',
        'NoAnswer' => 'Nao Atendida',
    );
    $key = reciclarNormalizeStatusKey($status);

    return array_key_exists($key, $labels) ? $labels[$key] : (string) $status;
}

function reciclarCsvEscape($value)
{
    $value = (string) $value;
    if ($value === '') {
        return '""';
    }

    return '"'.str_replace('"', "'", $value).'"';
}

function reciclarFormatDuration($seconds)
{
    if ($seconds === null || $seconds === '') {
        return '';
    }
    $seconds = (int) $seconds;

    return sprintf('%02d:%02d:%02d', floor($seconds / 3600), floor(($seconds % 3600) / 60), $seconds % 60);
}

function reciclarCopyableCell($value, $label)
{
    $value = trim((string) $value);
    if ($value === '') {
        return '<span class="reciclar-copy-empty">—</span>';
    }

    $escaped = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $labelEscaped = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');

    return '<button type="button" class="reciclar-copy-cell" data-copy="'.$escaped.'" data-label="'.$labelEscaped.'" title="Clique para copiar '.$labelEscaped.'">'.$escaped.'</button>';
}

$campaignId = isset($_GET['id_campaign']) ? (int) $_GET['id_campaign'] : 0;
$tipo = isset($_GET['tipo']) ? trim((string) $_GET['tipo']) : '';
$filtro = isset($_GET['filtro']) ? trim((string) $_GET['filtro']) : '';
$export = isset($_GET['export']) && $_GET['export'] === 'csv';
$period = reciclarListagemNormalizePeriod(
    $export ? 'all' : (isset($_GET['period']) ? $_GET['period'] : 'today')
);
$dateFromInput = isset($_GET['date_from']) ? trim((string) $_GET['date_from']) : '';
$dateToInput = isset($_GET['date_to']) ? trim((string) $_GET['date_to']) : '';
$perPage = reciclarListagemPerPage();
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

if ($campaignId <= 0 || $filtro === '' || !in_array($tipo, array('disposicao', 'status', 'dnc'), true)) {
    http_response_code(400);
    die('Parâmetros inválidos.');
}

try {
    $pdo = Banco::conectar();

    $stmtCampaign = $pdo->prepare('SELECT name FROM campaign WHERE id = :id LIMIT 1');
    $stmtCampaign->execute(array('id' => $campaignId));
    $campaignRow = $stmtCampaign->fetch(PDO::FETCH_ASSOC);
    if (!$campaignRow) {
        http_response_code(404);
        die('Campanha não encontrada.');
    }
    $campaignName = $campaignRow['name'];

    $dateRange = reciclarListagemResolveDateRange($period, $dateFromInput, $dateToInput);
    $period = $dateRange['period'];
    $dateFrom = $dateRange['from'];
    $dateTo = $dateRange['to'];
    $periodLabel = $dateRange['label'];

    $queryBase = array(
        'id_campaign' => $campaignId,
        'tipo'        => $tipo,
        'filtro'      => $filtro,
        'period'      => $period,
    );
    if ($period === 'custom') {
        $queryBase['date_from'] = $dateFrom;
        $queryBase['date_to'] = $dateTo;
    }

    $paloDb = new paloDB(Banco::dsnPalo());
    $dispSvc = new paloSantoCallDisposition($paloDb);
    $dispSvc->ensureSchema();

    $dispositionLabels = array();
    foreach ($dispSvc->listDispositions(false) as $d) {
        $dispositionLabels[$d['code']] = $d['label_pt'];
    }

    $fetchList = function ($currentPage) use ($dispSvc, $tipo, $campaignId, $filtro, $dateFrom, $dateTo, $export, $perPage) {
        $offset = $export ? null : ($currentPage - 1) * $perPage;
        $limit = $export ? null : $perPage;

        if ($tipo === 'disposicao') {
            return $dispSvc->searchCallsByDisposition($campaignId, $filtro, $dateFrom, $dateTo, $offset, $limit);
        }
        if ($tipo === 'dnc') {
            return $dispSvc->searchDncContacts($campaignId, $dateFrom, $dateTo, $offset, $limit);
        }

        return $dispSvc->searchCallsByStatus($campaignId, $filtro, $dateFrom, $dateTo, $offset, $limit);
    };

    if ($tipo === 'disposicao') {
        $filterLabel = isset($dispositionLabels[$filtro]) ? $dispositionLabels[$filtro] : $filtro;
        $filterTypeLabel = 'Classificação do agente';
    } elseif ($tipo === 'dnc') {
        $filterLabel = 'Não deseja receber chamadas (DNC)';
        $filterTypeLabel = 'Lista Não Ligar';
    } else {
        $filterLabel = reciclarStatusLabel($filtro);
        $filterTypeLabel = 'Status técnico do discador';
    }

    $searchResult = $fetchList($page);
    if ($searchResult === false) {
        die('Erro ao carregar listagem: '.$dispSvc->errMsg);
    }

    $totalRows = (int) $searchResult['total'];
    if (!$export) {
        $totalPages = max(1, (int) ceil($totalRows / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
            $searchResult = $fetchList($page);
            if ($searchResult === false) {
                die('Erro ao carregar listagem: '.$dispSvc->errMsg);
            }
        }
    }

    $rows = $searchResult['rows'];
    $mailingColumns = $dispSvc->listMailingColumnsForCampaign($campaignId);

    if ($export) {
        ini_set('max_execution_time', 3600);
        $safeName = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $campaignName);
        $safeFilter = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $filterLabel);
        $filename = $safeName.'_'.$safeFilter.'.csv';

        header('Cache-Control: private');
        header('Pragma: cache');
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="'.$filename.'"');

        $buildMailingValues = function (array $row) use ($mailingColumns) {
            $attrs = isset($row['mailing_attributes']) && is_array($row['mailing_attributes'])
                ? $row['mailing_attributes']
                : array();
            $values = array();
            foreach ($mailingColumns as $column) {
                $values[] = isset($attrs[$column]) ? $attrs[$column] : '';
            }

            return $values;
        };

        if ($tipo === 'dnc') {
            $headers = array_merge(
                array('Telefone'),
                $mailingColumns,
                array(
                    'Data inclusao DNC',
                    'Status tecnico',
                    'Tentativas',
                )
            );
        } else {
            $headers = array_merge(
                array('Telefone'),
                $mailingColumns,
                array(
                    'Status tecnico',
                    'Classificacao',
                    'Agente',
                    'Data/Hora',
                    'Duracao',
                    'Tentativas',
                    'Observacao',
                )
            );
        }
        echo implode(',', array_map('reciclarCsvEscape', $headers))."\r\n";

        foreach ($rows as $row) {
            if ($tipo === 'dnc') {
                $line = array_merge(
                    array(isset($row['phone']) ? $row['phone'] : ''),
                    $buildMailingValues($row),
                    array(
                        isset($row['dnc_date']) ? $row['dnc_date'] : '',
                        reciclarStatusLabel(isset($row['status']) ? $row['status'] : 'Pendente'),
                        isset($row['retries']) ? $row['retries'] : '0',
                    )
                );
                echo implode(',', array_map('reciclarCsvEscape', $line))."\r\n";
                continue;
            }

            $dispCode = isset($row['disposition_code']) ? (string) $row['disposition_code'] : '';
            $dispLabel = ($dispCode !== '' && isset($dispositionLabels[$dispCode]))
                ? $dispositionLabels[$dispCode]
                : $dispCode;
            $agent = isset($row['agent_number']) && $row['agent_number'] !== ''
                ? $row['agent_number']
                : (isset($row['disposition_agent']) ? $row['disposition_agent'] : '');

            $line = array_merge(
                array(isset($row['phone']) ? $row['phone'] : ''),
                $buildMailingValues($row),
                array(
                    reciclarStatusLabel(isset($row['status']) ? $row['status'] : ''),
                    $dispLabel,
                    $agent,
                    reciclarListagemRowDateTime($row, $tipo),
                    reciclarFormatDuration(isset($row['duration']) ? $row['duration'] : null),
                    isset($row['retries']) ? $row['retries'] : '',
                    isset($row['disposition_note']) ? $row['disposition_note'] : '',
                )
            );
            echo implode(',', array_map('reciclarCsvEscape', $line))."\r\n";
        }

        Banco::desconectar();
        exit;
    }

    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    $fromRow = $totalRows === 0 ? 0 : (($page - 1) * $perPage) + 1;
    $toRow = min($totalRows, $page * $perPage);
    $paginationPages = reciclarListagemPaginationPages($page, $totalPages);
    $periodOptions = reciclarListagemPeriodOptions();
    $exportUrl = reciclarListagemBuildUrl(
        array(
            'id_campaign' => $campaignId,
            'tipo'        => $tipo,
            'filtro'      => $filtro,
            'period'      => 'all',
        ),
        array('export' => 'csv')
    );
} catch (Throwable $th) {
    throw $th;
}
?>
<!DOCTYPE html>
<html lang="pt">
<head>
  <meta charset="UTF-8">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Listagem | Reciclar</title>
  <link rel="shortcut icon" href="./img/svg/logo.svg" type="image/x-icon">
  <link rel="stylesheet" href="./css/style.min.css">
  <link rel="stylesheet" href="./css/style-custom.css">
</head>
<body>
<div class="layer"></div>
<div class="page-flex">
  <div class="main-wrapper" style="margin-left:0;">
    <nav class="main-nav--bg">
      <div class="container main-nav">
        <div class="main-nav-start">
          <a href="/reciclar/index.php?id_campaign=<?=$campaignId?>" class="logo-wrapper" style="text-decoration:none;">
            <span class="logo-title">← Voltar</span>
          </a>
        </div>
        <div class="main-nav-end">
          <a href="<?=htmlspecialchars($exportUrl)?>"
             class="btn btn-primary reciclar-listagem-export-btn">
            <i data-feather="download" aria-hidden="true"></i>
            Exportar CSV
          </a>
        </div>
      </div>
    </nav>
    <main class="main users chart-page" id="skip-target">
      <div class="container">
        <div class="statuscamp main-title reciclar-listagem-header">
          <div>
            <h2 class="main-title">Campanha: <span class="subtitle"><?=htmlspecialchars($campaignName)?></span></h2>
            <h2 class="main-title"><?=htmlspecialchars($filterTypeLabel)?>: <span class="subtitle"><?=htmlspecialchars($filterLabel)?></span></h2>
            <p class="reciclar-listagem-meta">
              <strong><?=$totalRows?></strong> número(s) em <strong><?=htmlspecialchars($periodLabel)?></strong>
              <?php if ($totalRows > 0): ?>
              · exibindo <?=$fromRow?>–<?=$toRow?>
              <?php endif; ?>
            </p>
            <?php if ($tipo === 'dnc'): ?>
            <p class="reciclar-listagem-hint">
              Para voltar a discar estes contatos, remova-os em
              <a href="/index.php?menu=dont_call_list">Lista Não Ligar</a>.
            </p>
            <?php endif; ?>
          </div>
        </div>

        <form class="reciclar-listagem-filter" method="get" action="listagem.php">
          <input type="hidden" name="id_campaign" value="<?=$campaignId?>">
          <input type="hidden" name="tipo" value="<?=htmlspecialchars($tipo)?>">
          <input type="hidden" name="filtro" value="<?=htmlspecialchars($filtro)?>">
          <div class="reciclar-listagem-filter__group">
            <label for="period">Período</label>
            <select id="period" name="period">
              <?php foreach ($periodOptions as $value => $label): ?>
              <option value="<?=htmlspecialchars($value)?>" <?=$period === $value ? 'selected' : '';?>>
                <?=htmlspecialchars($label)?>
              </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="reciclar-listagem-filter__group reciclar-listagem-filter__group--dates">
            <label for="date_from">De</label>
            <input type="date" id="date_from" name="date_from" value="<?=htmlspecialchars($dateFrom ?: $dateFromInput)?>">
          </div>
          <div class="reciclar-listagem-filter__group reciclar-listagem-filter__group--dates">
            <label for="date_to">Até</label>
            <input type="date" id="date_to" name="date_to" value="<?=htmlspecialchars($dateTo ?: $dateToInput)?>">
          </div>
          <div class="reciclar-listagem-filter__actions">
            <button type="submit" class="reciclar-listagem-filter__submit">Filtrar</button>
          </div>
        </form>

        <div class="row">
          <div class="col-lg-12">
            <div class="users-table table-wrapper">
              <table class="posts-table reciclar-listagem-table">
                <thead>
                  <tr class="users-table-info">
                    <th>CNPJ</th>
                    <th>Telefone</th>
                    <?php if ($tipo === 'dnc'): ?>
                    <th>Incluído em DNC</th>
                    <th>Status técnico</th>
                    <th>Tentativas</th>
                    <?php else: ?>
                    <th>Data/Hora</th>
                    <th>Status técnico</th>
                    <th>Classificação</th>
                    <th>Agente</th>
                    <th>Duração</th>
                    <th>Tentativas</th>
                    <th>Observação</th>
                    <?php endif; ?>
                  </tr>
                </thead>
                <tbody>
                  <?php if ($totalRows === 0): ?>
                  <tr><td colspan="<?= $tipo === 'dnc' ? 5 : 9 ?>">Nenhum número encontrado para este filtro no período selecionado.</td></tr>
                  <?php elseif ($tipo === 'dnc'): foreach ($rows as $row): ?>
                  <tr>
                    <td><?=reciclarCopyableCell(isset($row['cnpj']) ? $row['cnpj'] : '', 'CNPJ')?></td>
                    <td><?=reciclarCopyableCell(isset($row['phone']) ? $row['phone'] : '', 'Telefone')?></td>
                    <td><?=htmlspecialchars(reciclarListagemRowDateTime($row, 'dnc') ?: '—')?></td>
                    <td><?=htmlspecialchars(reciclarStatusLabel(isset($row['status']) && $row['status'] !== '' ? $row['status'] : 'Pendente'))?></td>
                    <td><?=htmlspecialchars(isset($row['retries']) ? $row['retries'] : '0')?></td>
                  </tr>
                  <?php endforeach; else: foreach ($rows as $row):
                    $dispCode = isset($row['disposition_code']) ? (string) $row['disposition_code'] : '';
                    $dispLabel = ($dispCode !== '' && isset($dispositionLabels[$dispCode]))
                        ? $dispositionLabels[$dispCode]
                        : ($dispCode !== '' ? $dispCode : '—');
                    $agent = isset($row['agent_number']) && $row['agent_number'] !== ''
                        ? $row['agent_number']
                        : (isset($row['disposition_agent']) && $row['disposition_agent'] !== ''
                            ? $row['disposition_agent']
                            : '—');
                  ?>
                  <tr>
                    <td><?=reciclarCopyableCell(isset($row['cnpj']) ? $row['cnpj'] : '', 'CNPJ')?></td>
                    <td><?=reciclarCopyableCell(isset($row['phone']) ? $row['phone'] : '', 'Telefone')?></td>
                    <td><?=htmlspecialchars(reciclarListagemRowDateTime($row, $tipo) ?: '—')?></td>
                    <td><?=htmlspecialchars(reciclarStatusLabel(isset($row['status']) ? $row['status'] : ''))?></td>
                    <td><?=htmlspecialchars($dispLabel)?></td>
                    <td><?=htmlspecialchars($agent)?></td>
                    <td><?=htmlspecialchars(reciclarFormatDuration(isset($row['duration']) ? $row['duration'] : null) ?: '—')?></td>
                    <td><?=htmlspecialchars(isset($row['retries']) ? $row['retries'] : '0')?></td>
                    <td><?=htmlspecialchars(isset($row['disposition_note']) ? $row['disposition_note'] : '—')?></td>
                  </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>

            <?php if ($totalPages > 1): ?>
            <nav class="reciclar-listagem-pagination" aria-label="Paginação">
              <?php if ($page > 1): ?>
              <a href="<?=htmlspecialchars(reciclarListagemBuildUrl($queryBase, array('page' => $page - 1)))?>">Anterior</a>
              <?php endif; ?>

              <?php foreach ($paginationPages as $paginationPage): ?>
                <?php if ($paginationPage === '...'): ?>
                <span class="reciclar-listagem-pagination__ellipsis">…</span>
                <?php elseif ((int) $paginationPage === $page): ?>
                <span class="reciclar-listagem-pagination__current"><?=$paginationPage?></span>
                <?php else: ?>
                <a href="<?=htmlspecialchars(reciclarListagemBuildUrl($queryBase, array('page' => (int) $paginationPage)))?>"><?=$paginationPage?></a>
                <?php endif; ?>
              <?php endforeach; ?>

              <?php if ($page < $totalPages): ?>
              <a href="<?=htmlspecialchars(reciclarListagemBuildUrl($queryBase, array('page' => $page + 1)))?>">Próxima</a>
              <?php endif; ?>
            </nav>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </main>
    <footer class="footer">
      <div class="container footer--flex">
        <div class="footer-start"><p>2021 © Reciclar Dashboard</p></div>
      </div>
    </footer>
  </div>
</div>
<div id="reciclar-copy-toast" class="reciclar-copy-toast" role="status" aria-live="polite" hidden></div>
<script src="plugins/feather.min.js"></script>
<script src="js/script.js"></script>
<script>
(function () {
    var periodSelect = document.getElementById('period');
    var dateGroups = document.querySelectorAll('.reciclar-listagem-filter__group--dates');

    function toggleCustomDates() {
        var showCustom = periodSelect && periodSelect.value === 'custom';
        for (var i = 0; i < dateGroups.length; i++) {
            dateGroups[i].style.display = showCustom ? 'flex' : 'none';
        }
    }

    if (periodSelect) {
        periodSelect.addEventListener('change', toggleCustomDates);
        toggleCustomDates();
    }

    var toast = document.getElementById('reciclar-copy-toast');
    var toastTimer = null;

    function showToast(message) {
        if (!toast) {
            return;
        }
        toast.textContent = message;
        toast.hidden = false;
        toast.classList.add('is-visible');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            toast.classList.remove('is-visible');
            toast.hidden = true;
        }, 1800);
    }

    function copyText(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            return navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.left = '-9999px';
            document.body.appendChild(area);
            area.select();
            try {
                document.execCommand('copy') ? resolve() : reject();
            } catch (err) {
                reject(err);
            } finally {
                document.body.removeChild(area);
            }
        });
    }

    document.addEventListener('click', function (event) {
        var btn = event.target.closest('.reciclar-copy-cell');
        if (!btn) {
            return;
        }
        event.preventDefault();
        var value = btn.getAttribute('data-copy') || '';
        var label = btn.getAttribute('data-label') || 'Valor';
        if (!value) {
            return;
        }
        copyText(value).then(function () {
            btn.classList.add('is-copied');
            setTimeout(function () {
                btn.classList.remove('is-copied');
            }, 1200);
            showToast(label + ' copiado: ' + value);
        }).catch(function () {
            showToast('Não foi possível copiar');
        });
    });
})();
</script>
<?php Banco::desconectar(); ?>
</body>
</html>
