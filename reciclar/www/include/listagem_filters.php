<?php

function reciclarListagemPerPage()
{
    return 50;
}

function reciclarListagemPeriodOptions()
{
    return array(
        'today'    => 'Hoje',
        'yesterday'=> 'Ontem',
        '7days'    => 'Últimos 7 dias',
        '30days'   => 'Últimos 30 dias',
        'custom'   => 'Intervalo personalizado',
        'all'      => 'Todo o período',
    );
}

function reciclarListagemNormalizePeriod($period)
{
    $period = trim((string) $period);
    $options = reciclarListagemPeriodOptions();

    return array_key_exists($period, $options) ? $period : 'today';
}

function reciclarListagemResolveDateRange($period, $customFrom, $customTo)
{
    $period = reciclarListagemNormalizePeriod($period);
    $today = date('Y-m-d');

    if ($period === 'yesterday') {
        $day = date('Y-m-d', strtotime('-1 day'));

        return array(
            'period' => 'yesterday',
            'from'   => $day,
            'to'     => $day,
            'label'  => 'Ontem ('.reciclarListagemFormatDateBr($day).')',
        );
    }

    if ($period === '7days') {
        $from = date('Y-m-d', strtotime('-6 days'));

        return array(
            'period' => '7days',
            'from'   => $from,
            'to'     => $today,
            'label'  => 'Últimos 7 dias',
        );
    }

    if ($period === '30days') {
        $from = date('Y-m-d', strtotime('-29 days'));

        return array(
            'period' => '30days',
            'from'   => $from,
            'to'     => $today,
            'label'  => 'Últimos 30 dias',
        );
    }

    if ($period === 'all') {
        return array(
            'period' => 'all',
            'from'   => null,
            'to'     => null,
            'label'  => 'Todo o período',
        );
    }

    if ($period === 'custom') {
        $from = reciclarListagemNormalizeDateInput($customFrom, $today);
        $to = reciclarListagemNormalizeDateInput($customTo, $from);
        if ($from > $to) {
            $swap = $from;
            $from = $to;
            $to = $swap;
        }

        return array(
            'period' => 'custom',
            'from'   => $from,
            'to'     => $to,
            'label'  => reciclarListagemFormatDateBr($from).' até '.reciclarListagemFormatDateBr($to),
        );
    }

    return array(
        'period' => 'today',
        'from'   => $today,
        'to'     => $today,
        'label'  => 'Hoje ('.reciclarListagemFormatDateBr($today).')',
    );
}

function reciclarListagemNormalizeDateInput($value, $fallback)
{
    $value = trim((string) $value);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return $value;
    }

    return $fallback;
}

function reciclarListagemFormatDateBr($date)
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $date, $matches)) {
        return (string) $date;
    }

    return $matches[3].'/'.$matches[2].'/'.$matches[1];
}

function reciclarListagemRowDateTime(array $row, $tipo = 'status')
{
    $fields = $tipo === 'dnc'
        ? array('dnc_date', 'call_datetime', 'disposition_at', 'start_time', 'fecha_llamada', 'datetime_originate')
        : array('call_datetime', 'disposition_at', 'start_time', 'fecha_llamada', 'datetime_originate');

    foreach ($fields as $field) {
        if (isset($row[$field]) && trim((string) $row[$field]) !== '') {
            return (string) $row[$field];
        }
    }

    return '';
}

function reciclarListagemBuildUrl(array $baseParams, array $overrides = array())
{
    $params = array_merge($baseParams, $overrides);
    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            unset($params[$key]);
        }
    }

    return '/reciclar/listagem.php?'.http_build_query($params);
}

function reciclarListagemPaginationPages($currentPage, $totalPages, $radius = 2)
{
    $pages = array();
    $start = max(1, $currentPage - $radius);
    $end = min($totalPages, $currentPage + $radius);

    if ($start > 1) {
        $pages[] = 1;
        if ($start > 2) {
            $pages[] = '...';
        }
    }

    for ($page = $start; $page <= $end; $page++) {
        $pages[] = $page;
    }

    if ($end < $totalPages) {
        if ($end < $totalPages - 1) {
            $pages[] = '...';
        }
        $pages[] = $totalPages;
    }

    return $pages;
}
