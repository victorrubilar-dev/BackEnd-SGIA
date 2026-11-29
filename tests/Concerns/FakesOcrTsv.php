<?php

namespace Tests\Concerns;

/**
 * Convierte un texto en la salida TSV de Tesseract con coordenadas sintéticas: cada carácter mide
 * 10 px y cada línea 20 px (separadas por 30). Así un `Process::fake()` describe la misma factura
 * que el texto, con las columnas donde están los caracteres.
 */
trait FakesOcrTsv
{
    protected function ocrTsv(string $text): string
    {
        $rows = ["level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext"];

        foreach (preg_split('/\R/u', $text) as $i => $line) {
            preg_match_all('/\S+/u', $line, $words, PREG_OFFSET_CAPTURE);

            foreach ($words[0] as $j => [$word, $offset]) {
                $left = mb_strlen(substr($line, 0, $offset)) * 10;
                $rows[] = implode("\t", [5, 1, 1, 1, $i + 1, $j + 1, $left, $i * 30, mb_strlen($word) * 10, 20, 95, $word]);
            }
        }

        return implode("\n", $rows)."\n";
    }
}
