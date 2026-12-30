<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/** Builds plain-text .docx and .pdf files without Composer packages. */
class SimpleDocuments
{
    public static function docx(string $text): string
    {
        $paragraphs = '';
        foreach (preg_split('/\R/u', $text) ?: [''] as $line) {
            $line = preg_replace('/[^\x{9}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $line);
            $line = htmlspecialchars($line, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $paragraphs .= '<w:p><w:r><w:t xml:space="preserve">' . $line . '</w:t></w:r></w:p>';
        }

        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the Word file.');
        }
        $zip->addFromString('[Content_Types].xml', $head
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', $head
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>');
        $zip->addFromString('word/document.xml', $head
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            . $paragraphs
            . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440"/></w:sectPr>'
            . '</w:body></w:document>');
        $zip->close();

        $bytes = file_get_contents($tmp);
        unlink($tmp);

        return $bytes;
    }

    /** A4, Courier 11pt. Latin characters only (covers English and Spanish). */
    public static function pdf(string $text): string
    {
        $text = str_replace("\t", '    ', $text);
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        $encoded = $encoded === false ? '' : $encoded;

        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $encoded) as $line) {
            array_push($lines, ...explode("\n", wordwrap($line, 72, "\n", true)));
        }
        $pages = array_chunk($lines ?: [''], 52);

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        $n = 4;
        foreach ($pages as $page) {
            $stream = "BT /F1 11 Tf 14 TL 60 790 Td\n";
            foreach ($page as $line) {
                $stream .= '(' . strtr($line, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ") Tj T*\n";
            }
            $stream .= 'ET';
            $objects[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents ' . ($n + 1) . ' 0 R >>';
            $objects[$n + 1] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
            $kids[] = $n . ' 0 R';
            $n += 2;
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
    }
}
