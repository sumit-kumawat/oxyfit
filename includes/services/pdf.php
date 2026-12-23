<?php
// OxyFit - Pure PHP Lightweight PDF Document Generator (PDF 1.4)
// Generates genuine downloadable PDF binaries with tables & headers without external dependencies.

function pdfEscapeText($text) {
    $text = (string)$text;
    // Transcode Unicode to Windows-1252 (WinAnsiEncoding) so non-ASCII text like currency symbols renders properly.
    $map = [
        '₹' => 'Rs. ',
        '–' => '-', '—' => '-', '−' => '-',
        '‘' => "'", '’' => "'", '“' => '"', '”' => '"',
        '…' => '...', '•' => '-', "\xC2\xA0" => ' ',
        '→' => '->', '←' => '<-', '≤' => '<=', '≥' => '>=', '×' => 'x', '✓' => 'v', '✔' => 'v',
        "\t" => ' ', "\r" => ' ', "\n" => ' '
    ];
    $text = strtr($text, $map);

    $converted = false;
    if (function_exists('iconv')) {
        $encoded = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        if ($encoded !== false) {
            $text = $encoded;
            $converted = true;
        }
    }
    if (!$converted && function_exists('mb_convert_encoding')) {
        $encoded = @mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        if (is_string($encoded)) {
            $text = $encoded;
            $converted = true;
        }
    }
    if (!$converted) {
        $text = preg_replace('/[^\x20-\x7E]/', ' ', $text);
    }

    // Strip remaining PDF control characters while preserving printable WinAnsi bytes.
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', $text);
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
}

function pdfTruncateText($text, $maxChars) {
    $text = (string)$text;
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $maxChars, 'UTF-8');
    }
    return substr($text, 0, $maxChars);
}

function generateSimpleReportPdf($title, $subtitle, array $summaryLines, array $headers, array $rows) {
    $pages = [];
    $y = 770;
    $pageStreams = [];
    $current = [];

    $addLine = function ($str, $x, $yPos, $size = 10, $bold = false) use (&$current) {
        $font = $bold ? 'F2' : 'F1';
        $escaped = pdfEscapeText($str);
        $current[] = "BT /{$font} {$size} Tf {$x} {$yPos} Td ({$escaped}) Tj ET";
    };

    $startPage = function ($isFirst = false) use (&$current, &$y, $title, $subtitle, $summaryLines, $headers, $addLine) {
        $current = [];
        $y = 780;
        // Header Bar
        $current[] = "0.85 0.02 0.16 rg 36 765 523 28 re f 0 0 0 rg";
        $current[] = "1 1 1 rg";
        $addLine($title, 44, 775, 13, true);
        $current[] = "0 0 0 rg";
        $y = 746;
        $addLine($subtitle, 36, $y, 9, false);
        $y -= 16;

        if ($isFirst && !empty($summaryLines)) {
            foreach ($summaryLines as $sl) {
                $addLine($sl, 36, $y, 9, true);
                $y -= 13;
            }
            $y -= 6;
        }

        // Table Header
        $current[] = "0.94 0.96 0.98 rg 36 " . ($y - 4) . " 523 16 re f 0 0 0 rg";
        $colCount = max(1, count($headers));
        $colWidth = 515 / $colCount;
        foreach ($headers as $i => $h) {
            $addLine(pdfTruncateText($h, 22), 40 + ($i * $colWidth), $y, 8, true);
        }
        $y -= 18;
    };

    $startPage(true);

    $colCount = max(1, count($headers));
    $colWidth = 515 / $colCount;

    foreach ($rows as $row) {
        if ($y < 52) {
            $pageStreams[] = implode("\n", $current);
            $startPage(false);
        }
        foreach ($row as $i => $cell) {
            $maxChars = max(10, (int)floor($colWidth / 5));
            $addLine(pdfTruncateText($cell, $maxChars), 40 + ($i * $colWidth), $y, 8, false);
        }
        $y -= 14;
    }

    if (empty($rows)) {
        $addLine('No records available for the selected filters.', 40, $y, 9, false);
    }

    $pageStreams[] = implode("\n", $current);

    // Build PDF object table
    $objects = [];
    $objects[] = "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj";

    $pageObjIds = [];
    $nextId = 5; // 3 = F1, 4 = F2
    foreach ($pageStreams as $idx => $streamContent) {
        $pageObjId = $nextId++;
        $contentObjId = $nextId++;
        $pageObjIds[] = $pageObjId;
        $len = strlen($streamContent);
        $objects[$pageObjId] = "{$pageObjId} 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$contentObjId} 0 R >> endobj";
        $objects[$contentObjId] = "{$contentObjId} 0 obj << /Length {$len} >> stream\n{$streamContent}\nendstream endobj";
    }

    $kidsStr = implode(' ', array_map(fn($id) => "{$id} 0 R", $pageObjIds));
    $objects[2] = "2 0 obj << /Type /Pages /Kids [{$kidsStr}] /Count " . count($pageObjIds) . " >> endobj";
    $objects[3] = "3 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >> endobj";
    $objects[4] = "4 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >> endobj";

    ksort($objects);

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $id => $objBody) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $objBody . "\n";
    }
    $xrefOffset = strlen($pdf);
    $totalObjs = count($objects) + 1;
    $pdf .= "xref\n0 {$totalObjs}\n0000000000 65535 f \n";
    for ($i = 1; $i < $totalObjs; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
    }
    $pdf .= "trailer << /Size {$totalObjs} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF";

    return $pdf;
}
