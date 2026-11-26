<?php

require_once dirname(__FILE__).'/PhoneValidator.php';

class SpreadsheetReader
{
    var $errMsg = '';

    public function readPreview($filePath, $encoding = 'UTF-8', $maxRows = 10, $formatHint = null)
    {
        $ext = $this->_resolveFormat($filePath, $formatHint);
        if ($ext === 'xls') {
            $this->errMsg = _tr('XLS format not supported, please save as XLSX or CSV');
            return false;
        }
        if (in_array($ext, array('csv', 'txt'), true)) {
            return $this->_readCsv($filePath, $encoding, $maxRows, true);
        }
        if ($ext === 'xlsx') {
            return $this->_readXlsx($filePath, $maxRows, true);
        }
        $this->errMsg = _tr('Unsupported file format');
        return false;
    }

    public function readAll($filePath, $encoding = 'UTF-8', $skipHeader = false, $formatHint = null)
    {
        $ext = $this->_resolveFormat($filePath, $formatHint);
        if (in_array($ext, array('csv', 'txt'), true)) {
            $result = $this->_readCsv($filePath, $encoding, null, !$skipHeader);
        } elseif ($ext === 'xlsx') {
            $result = $this->_readXlsx($filePath, null, !$skipHeader);
        } else {
            $this->errMsg = _tr('Unsupported file format');
            return false;
        }
        if ($result === false) {
            return false;
        }
        if ($skipHeader && count($result['rows']) > 0) {
            $result['headers'] = $result['rows'][0];
            $result['rows'] = array_slice($result['rows'], 1);
            $result['has_header'] = true;
        }
        return $result;
    }

    private function _resolveFormat($filePath, $formatHint = null)
    {
        if (is_string($formatHint) && $formatHint !== '') {
            $hint = strtolower(preg_replace('/[^a-z0-9]/', '', $formatHint));
            if (in_array($hint, array('csv', 'txt', 'xlsx', 'xls'), true)) {
                return $hint;
            }
        }

        $ext = strtolower((string)pathinfo($filePath, PATHINFO_EXTENSION));
        if (in_array($ext, array('csv', 'txt', 'xlsx', 'xls'), true)) {
            return $ext;
        }

        $head = @file_get_contents($filePath, false, null, 0, 4);
        if ($head === "PK\x03\x04") {
            return 'xlsx';
        }

        return 'csv';
    }

    private function _readCsv($filePath, $encoding, $maxRows, $detectHeader)
    {
        $sample = file_get_contents($filePath, false, null, 0, 8192);
        if ($sample === false) {
            $this->errMsg = _tr('Cannot read file');
            return false;
        }
        $delimiter = $this->_detectDelimiter($sample);
        $h = fopen($filePath, 'rt');
        if (!$h) {
            $this->errMsg = _tr('Cannot open file');
            return false;
        }

        $rows = array();
        $lineNum = 0;
        while (($row = fgetcsv($h, 0, $delimiter)) !== false) {
            $lineNum++;
            if (function_exists('mb_convert_encoding')) {
                foreach ($row as $k => $v) {
                    $row[$k] = mb_convert_encoding($v, 'UTF-8', $encoding);
                }
            }
            $rows[] = array_map('trim', $row);
            if (!is_null($maxRows) && count($rows) >= $maxRows + 1) {
                break;
            }
        }
        fclose($h);

        return $this->_buildResult($rows, $detectHeader, $delimiter);
    }

    private function _detectDelimiter($sample)
    {
        $candidates = array(';', ',', "\t", '|');
        $best = ',';
        $bestScore = -1;
        $lines = preg_split('/\r\n|\r|\n/', $sample, 3);
        $probe = isset($lines[0]) ? $lines[0] : $sample;
        foreach ($candidates as $delim) {
            $count = substr_count($probe, $delim);
            if ($count > $bestScore) {
                $bestScore = $count;
                $best = $delim;
            }
        }
        return $best;
    }

    private function _readXlsx($filePath, $maxRows, $detectHeader)
    {
        if (!is_executable('/usr/bin/unzip')) {
            $this->errMsg = _tr('XLSX requires unzip utility on server');
            return false;
        }
        $sharedStrings = $this->_xlsxSharedStrings($filePath);
        $sheetXml = $this->_xlsxSheetXml($filePath);
        if ($sheetXml === false) {
            return false;
        }
        $rows = $this->_parseSheetXml($sheetXml, $sharedStrings, $maxRows);
        return $this->_buildResult($rows, $detectHeader, ',');
    }

    private function _xlsxSharedStrings($filePath)
    {
        $xml = $this->_unzipEntry($filePath, 'xl/sharedStrings.xml');
        if ($xml === '') {
            return array();
        }
        $doc = @simplexml_load_string($xml);
        if ($doc === false) {
            return array();
        }
        $strings = array();
        foreach ($doc->si as $si) {
            if (isset($si->t)) {
                $strings[] = (string)$si->t;
            } else {
                $text = '';
                foreach ($si->r as $run) {
                    $text .= (string)$run->t;
                }
                $strings[] = $text;
            }
        }
        return $strings;
    }

    private function _xlsxSheetXml($filePath)
    {
        foreach (array('xl/worksheets/sheet1.xml', 'xl/worksheets/Sheet1.xml') as $entry) {
            $xml = $this->_unzipEntry($filePath, $entry);
            if ($xml !== '') {
                return $xml;
            }
        }
        $this->errMsg = _tr('Cannot read worksheet from XLSX file');
        return false;
    }

    private function _unzipEntry($filePath, $entry)
    {
        $cmd = 'unzip -p '.escapeshellarg($filePath).' '.escapeshellarg($entry).' 2>/dev/null';
        return (string)shell_exec($cmd);
    }

    private function _parseSheetXml($xml, $sharedStrings, $maxRows)
    {
        $doc = @simplexml_load_string($xml);
        if ($doc === false) {
            $this->errMsg = _tr('Invalid XLSX worksheet');
            return array();
        }
        $rows = array();
        $ns = $doc->getNamespaces(true);
        $mainNs = isset($ns['']) ? $ns[''] : 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        foreach ($doc->sheetData->row as $row) {
            $cells = array();
            $maxCol = 0;
            foreach ($row->c as $cell) {
                $ref = (string)$cell['r'];
                $colIndex = $this->_colRefToIndex(preg_replace('/\d+/', '', $ref));
                $type = (string)$cell['t'];
                $value = isset($cell->v) ? (string)$cell->v : '';
                if ($type === 's' && $value !== '' && isset($sharedStrings[(int)$value])) {
                    $value = $sharedStrings[(int)$value];
                }
                $cells[$colIndex] = trim($value);
                if ($colIndex > $maxCol) {
                    $maxCol = $colIndex;
                }
            }
            $line = array();
            for ($i = 0; $i <= $maxCol; $i++) {
                $line[] = isset($cells[$i]) ? $cells[$i] : '';
            }
            $rows[] = $line;
            if (!is_null($maxRows) && count($rows) >= $maxRows + 1) {
                break;
            }
        }
        return $rows;
    }

    private function _colRefToIndex($letters)
    {
        $letters = strtoupper($letters);
        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = $index * 26 + (ord($letters[$i]) - 64);
        }
        return $index - 1;
    }

    private function _buildResult($rows, $detectHeader, $delimiter)
    {
        if (count($rows) === 0) {
            $this->errMsg = _tr('File is empty');
            return false;
        }

        $headers = array();
        $dataRows = $rows;
        $hasHeader = false;

        if ($detectHeader && $this->_rowLooksLikeHeader($rows[0])) {
            $headers = $rows[0];
            $dataRows = array_slice($rows, 1);
            $hasHeader = true;
        } else {
            $colCount = count($rows[0]);
            for ($i = 0; $i < $colCount; $i++) {
                $headers[] = _tr('Column').' '.($i + 1);
            }
        }

        $normalizedHeaders = array();
        foreach ($headers as $i => $label) {
            $label = trim((string)$label);
            if ($label === '') {
                $label = _tr('Column').' '.($i + 1);
            }
            $normalizedHeaders[] = $label;
        }

        return array(
            'headers'       => $normalizedHeaders,
            'rows'          => $dataRows,
            'has_header'    => $hasHeader,
            'delimiter'     => $delimiter,
            'column_count'  => count($normalizedHeaders),
        );
    }

    private function _rowLooksLikeHeader($row)
    {
        $nonEmpty = 0;
        $numeric = 0;
        foreach ($row as $cell) {
            $cell = trim((string)$cell);
            if ($cell === '') {
                continue;
            }
            $nonEmpty++;
            if (preg_match('/^\d+$/', $cell) && PhoneValidator::isValid($cell)) {
                $numeric++;
            }
        }
        if ($nonEmpty === 0) {
            return false;
        }
        return ($numeric / $nonEmpty) < 0.5;
    }

    public function guessCnpjColumn($headers, $rows, $excludeCol = null)
    {
        $patterns = array('cnpj', 'documento', 'cpf_cnpj', 'cpfcnpj');
        foreach ($headers as $idx => $header) {
            if (!is_null($excludeCol) && (int)$idx === (int)$excludeCol) {
                continue;
            }
            $h = strtolower((string)$header);
            foreach ($patterns as $p) {
                if (strpos($h, $p) !== false) {
                    return $idx;
                }
            }
        }

        require_once dirname(__FILE__).'/CnpjValidator.php';
        $bestIdx = null;
        $bestScore = -1;
        $sample = array_slice($rows, 0, min(20, count($rows)));
        for ($col = 0; $col < count($headers); $col++) {
            if (!is_null($excludeCol) && (int)$col === (int)$excludeCol) {
                continue;
            }
            $score = 0;
            $checked = 0;
            foreach ($sample as $row) {
                if (!isset($row[$col])) {
                    continue;
                }
                $checked++;
                if (CnpjValidator::isValid($row[$col])) {
                    $score++;
                }
            }
            if ($checked > 0 && $score > $bestScore) {
                $bestScore = $score;
                $bestIdx = $col;
            }
        }

        return $bestIdx;
    }

    public function guessPhoneColumn($headers, $rows)
    {
        $patterns = array('telefone', 'tel', 'fone', 'celular', 'phone', 'mobile', 'whatsapp', 'numero', 'número');
        foreach ($headers as $idx => $header) {
            $h = strtolower((string)$header);
            foreach ($patterns as $p) {
                if (strpos($h, $p) !== false) {
                    return $idx;
                }
            }
        }
        $bestIdx = 0;
        $bestScore = -1;
        $sample = array_slice($rows, 0, min(20, count($rows)));
        for ($col = 0; $col < count($headers); $col++) {
            $score = 0;
            $checked = 0;
            foreach ($sample as $row) {
                if (!isset($row[$col])) {
                    continue;
                }
                $checked++;
                if (PhoneValidator::isValid($row[$col])) {
                    $score++;
                }
            }
            if ($checked > 0 && $score > $bestScore) {
                $bestScore = $score;
                $bestIdx = $col;
            }
        }
        return $bestIdx;
    }
}
