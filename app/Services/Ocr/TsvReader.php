<?php

namespace App\Services\Ocr;

/**
 * Lee la salida TSV de Tesseract (`tesseract … tsv`) y de `pdftotext -tsv`: ambas traen una
 * fila por palabra (`level` 5) con su caja. Las columnas se ubican por el encabezado porque el
 * orden de `par_num` y `block_num` cambia entre las dos herramientas.
 */
final class TsvReader
{
    private const REQUIRED = ['level', 'page_num', 'left', 'top', 'width', 'height', 'conf', 'text'];

    /** @return list<OcrWord>|null `null` si la salida no es TSV (por ejemplo, texto plano). */
    public static function parse(string $output): ?array
    {
        $rows = preg_split('/\R/u', $output) ?: [];
        $header = array_flip(explode("\t", trim((string) array_shift($rows))));

        if (array_diff(self::REQUIRED, array_keys($header)) !== []) {
            return null;
        }

        $words = [];

        foreach ($rows as $row) {
            $cols = explode("\t", $row);

            if (count($cols) <= $header['text'] || $cols[$header['level']] !== '5') {
                continue;
            }

            $text = trim($cols[$header['text']]);

            // Tesseract marca con conf -1 lo que no es palabra; pdftotext agrega ###PAGE###, ###FLOW###…
            if ($text === '' || (float) $cols[$header['conf']] < 0 || str_starts_with($text, '###')) {
                continue;
            }

            $words[] = new OcrWord(
                $text,
                (float) $cols[$header['left']],
                (float) $cols[$header['top']],
                (float) $cols[$header['width']],
                (float) $cols[$header['height']],
                (int) $cols[$header['page_num']],
            );
        }

        return $words;
    }
}
