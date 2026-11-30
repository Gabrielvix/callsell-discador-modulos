<?php

function reciclarWeekdayLabels()
{
    return array(
        0 => 'Segunda',
        1 => 'Terça',
        2 => 'Quarta',
        3 => 'Quinta',
        4 => 'Sexta',
        5 => 'Sábado',
        6 => 'Domingo',
    );
}

function reciclarWeekdayLabelsFull()
{
    return array(
        0 => 'Segunda-feira',
        1 => 'Terça-feira',
        2 => 'Quarta-feira',
        3 => 'Quinta-feira',
        4 => 'Sexta-feira',
        5 => 'Sábado',
        6 => 'Domingo',
    );
}

function reciclarSalesDispositionCodes()
{
    return array('INTERESTED', 'QUALIFIED', 'CLIENTE_VIVO', 'SCHEDULED');
}

function reciclarHistoricoPeriodOptions()
{
    return array(
        'all' => 'Todo o período',
        '7'   => 'Últimos 7 dias',
        '30'  => 'Últimos 30 dias',
        '90'  => 'Últimos 90 dias',
    );
}

function reciclarHistoricoNormalizePeriod($period)
{
    $period = trim((string) $period);
    $options = reciclarHistoricoPeriodOptions();

    return array_key_exists($period, $options) ? $period : 'all';
}

function reciclarHistoricoCallDateExpression()
{
    return 'COALESCE(c.start_time, c.fecha_llamada, c.datetime_originate)';
}

function reciclarHistoricoDispositionDateExpression()
{
    return 'COALESCE(c.disposition_at, c.start_time, c.fecha_llamada, c.datetime_originate)';
}

function reciclarHistoricoBuildPeriodSql($period, $dateExpression, array &$params)
{
    if ($period === 'all') {
        return '';
    }

    $days = (int) $period;
    if ($days <= 0) {
        return '';
    }

    $params[] = date('Y-m-d 00:00:00', strtotime('-'.$days.' days'));

    return ' AND '.$dateExpression.' >= ? ';
}

function reciclarHistoricoInitWeekdayBuckets()
{
    $buckets = array();
    foreach (array_keys(reciclarWeekdayLabels()) as $dow) {
        $buckets[$dow] = array(
            'total_calls'      => 0,
            'answered'         => 0,
            'classified'       => 0,
            'sales'            => 0,
            'success_rate'     => 0.0,
            'conversion_rate'  => 0.0,
        );
    }

    return $buckets;
}

function reciclarHistoricoComputeRates(array &$bucket)
{
    if ($bucket['total_calls'] > 0) {
        $bucket['success_rate'] = round(($bucket['answered'] / $bucket['total_calls']) * 100, 1);
    }
    if ($bucket['answered'] > 0) {
        $bucket['conversion_rate'] = round(($bucket['sales'] / $bucket['answered']) * 100, 1);
    }
}

function reciclarHistoricoFetchCallsByWeekday(PDO $pdo, $campaignId, $period = 'all')
{
    $campaignId = (int) $campaignId;
    $period = reciclarHistoricoNormalizePeriod($period);
    $dateExpression = reciclarHistoricoCallDateExpression();
    $params = array($campaignId);
    $periodSql = reciclarHistoricoBuildPeriodSql($period, $dateExpression, $params);

    $sql = <<<SQL
SELECT
    WEEKDAY({$dateExpression}) AS dow,
    COUNT(*) AS total_calls,
    SUM(
        CASE
            WHEN LOWER(TRIM(IFNULL(c.status, ''))) IN ('success', 'answer', 'answered') THEN 1
            ELSE 0
        END
    ) AS answered,
    SUM(
        CASE
            WHEN c.disposition_code IS NOT NULL AND c.disposition_code != '' THEN 1
            ELSE 0
        END
    ) AS classified
FROM calls c
WHERE c.id_campaign = ?
  AND {$dateExpression} IS NOT NULL
  AND c.retries > 0
{$periodSql}
GROUP BY dow
ORDER BY dow
SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $buckets = reciclarHistoricoInitWeekdayBuckets();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dow = (int) $row['dow'];
        if (!array_key_exists($dow, $buckets)) {
            continue;
        }

        $buckets[$dow]['total_calls'] = (int) $row['total_calls'];
        $buckets[$dow]['answered'] = (int) $row['answered'];
        $buckets[$dow]['classified'] = (int) $row['classified'];
    }

    return $buckets;
}

function reciclarHistoricoFetchSalesByWeekday(PDO $pdo, $campaignId, $period = 'all')
{
    $campaignId = (int) $campaignId;
    $period = reciclarHistoricoNormalizePeriod($period);
    $dateExpression = reciclarHistoricoDispositionDateExpression();
    $params = array($campaignId);
    $periodSql = reciclarHistoricoBuildPeriodSql($period, $dateExpression, $params);
    $salesCodes = reciclarSalesDispositionCodes();
    $placeholders = implode(',', array_fill(0, count($salesCodes), '?'));
    $params = array_merge($params, $salesCodes);

    $sql = <<<SQL
SELECT
    WEEKDAY({$dateExpression}) AS dow,
    COUNT(*) AS sales
FROM calls c
WHERE c.id_campaign = ?
  AND {$dateExpression} IS NOT NULL
  AND c.disposition_code IN ({$placeholders})
{$periodSql}
GROUP BY dow
ORDER BY dow
SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $salesByDay = array_fill_keys(array_keys(reciclarWeekdayLabels()), 0);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dow = (int) $row['dow'];
        if (array_key_exists($dow, $salesByDay)) {
            $salesByDay[$dow] = (int) $row['sales'];
        }
    }

    return $salesByDay;
}

function reciclarHistoricoFetchDispositionsByWeekday(PDO $pdo, $campaignId, $period = 'all')
{
    $campaignId = (int) $campaignId;
    $period = reciclarHistoricoNormalizePeriod($period);
    $dateExpression = reciclarHistoricoDispositionDateExpression();
    $params = array($campaignId);
    $periodSql = reciclarHistoricoBuildPeriodSql($period, $dateExpression, $params);

    $sql = <<<SQL
SELECT
    WEEKDAY({$dateExpression}) AS dow,
    c.disposition_code AS code,
    COUNT(*) AS total
FROM calls c
WHERE c.id_campaign = ?
  AND {$dateExpression} IS NOT NULL
  AND c.disposition_code IS NOT NULL
  AND c.disposition_code != ''
{$periodSql}
GROUP BY dow, c.disposition_code
ORDER BY dow ASC, total DESC
SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $matrix = array();
    $codes = array();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dow = (int) $row['dow'];
        $code = (string) $row['code'];
        $total = (int) $row['total'];

        if (!array_key_exists($dow, reciclarWeekdayLabels())) {
            continue;
        }

        if (!isset($matrix[$code])) {
            $matrix[$code] = array_fill_keys(array_keys(reciclarWeekdayLabels()), 0);
            $codes[$code] = 0;
        }

        $matrix[$code][$dow] = $total;
        $codes[$code] += $total;
    }

    arsort($codes);

    return array(
        'matrix' => $matrix,
        'totals' => $codes,
    );
}

function reciclarHistoricoBuildSummary(array $callsByDay, array $salesByDay)
{
    $summary = $callsByDay;
    $bestSalesDay = null;
    $bestSalesValue = -1;
    $bestConversionDay = null;
    $bestConversionValue = -1.0;

    foreach ($summary as $dow => &$bucket) {
        $bucket['sales'] = isset($salesByDay[$dow]) ? (int) $salesByDay[$dow] : 0;
        reciclarHistoricoComputeRates($bucket);

        if ($bucket['sales'] > $bestSalesValue) {
            $bestSalesValue = $bucket['sales'];
            $bestSalesDay = $dow;
        }

        if ($bucket['conversion_rate'] > $bestConversionValue && $bucket['answered'] > 0) {
            $bestConversionValue = $bucket['conversion_rate'];
            $bestConversionDay = $dow;
        }
    }
    unset($bucket);

    return array(
        'days'                 => $summary,
        'best_sales_day'       => $bestSalesDay,
        'best_conversion_day'  => $bestConversionDay,
        'total_calls'          => array_sum(array_column($summary, 'total_calls')),
        'total_answered'       => array_sum(array_column($summary, 'answered')),
        'total_sales'          => array_sum($salesByDay),
    );
}
