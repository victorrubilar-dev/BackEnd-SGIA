<?php

namespace App\Services\Ocr;

/**
 * Arma renglones a partir de las palabras y reconstruye un texto con las columnas separadas por
 * varios espacios, como `pdftotext -layout`, para que las regex de folio, proveedor y total sigan
 * funcionando.
 */
final class LayoutBuilder
{
    /**
     * Agrupa por solapamiento vertical y no por `block/par/line` de Tesseract, que a veces parte una
     * fila de la tabla en varios bloques.
     *
     * @param  list<OcrWord>  $words
     * @return list<OcrLine> ordenados por página y altura.
     */
    public static function lines(array $words): array
    {
        $lines = [];

        foreach (self::byPage($words) as $page => $pageWords) {
            $pageWords = self::withoutNoise($pageWords);
            usort($pageWords, fn (OcrWord $a, OcrWord $b) => $a->centerY() <=> $b->centerY());

            /** @var list<array{cy: float, h: float, words: list<OcrWord>}> $groups */
            $groups = [];

            foreach ($pageWords as $word) {
                $best = null;
                $bestDistance = INF;

                foreach ($groups as $i => $group) {
                    $distance = abs($word->centerY() - $group['cy']);

                    if ($distance <= 0.5 * max($word->height, $group['h']) && $distance < $bestDistance) {
                        [$best, $bestDistance] = [$i, $distance];
                    }
                }

                if ($best === null) {
                    $groups[] = ['cy' => $word->centerY(), 'h' => $word->height, 'words' => [$word]];

                    continue;
                }

                $groups[$best]['words'][] = $word;
                $count = count($groups[$best]['words']);
                $groups[$best]['cy'] += ($word->centerY() - $groups[$best]['cy']) / $count;
                $groups[$best]['h'] = self::median(array_map(fn (OcrWord $w) => $w->height, $groups[$best]['words']));
            }

            usort($groups, fn (array $a, array $b) => $a['cy'] <=> $b['cy']);

            foreach ($groups as $group) {
                $sorted = $group['words'];
                usort($sorted, fn (OcrWord $a, OcrWord $b) => $a->left <=> $b->left);
                $lines[] = new OcrLine($page, $sorted);
            }
        }

        return $lines;
    }

    /**
     * Un espacio entre palabras de la misma frase; dos o más cuando el hueco supera un carácter y
     * medio, proporcional al hueco.
     *
     * @param  list<OcrLine>  $lines
     */
    public static function text(array $lines): string
    {
        $widths = [];

        foreach ($lines as $line) {
            foreach ($line->words as $word) {
                if (mb_strlen($word->text) >= 2) {
                    $widths[$line->page][] = $word->width / mb_strlen($word->text);
                }
            }
        }

        $out = [];

        foreach ($lines as $line) {
            $charWidth = max(self::median($widths[$line->page] ?? []), 0.0001);
            $text = '';
            $previous = null;

            foreach ($line->words as $word) {
                if ($previous !== null) {
                    $gap = ($word->left - $previous->right()) / $charWidth;
                    $text .= str_repeat(' ', $gap < 1.5 ? 1 : max(2, (int) round($gap)));
                }

                $text .= $word->text;
                $previous = $word;
            }

            $out[] = $text;
        }

        return implode("\n", $out);
    }

    /** @param  list<float>  $values */
    public static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * @param  list<OcrWord>  $words
     * @return array<int, list<OcrWord>>
     */
    private static function byPage(array $words): array
    {
        $pages = [];

        foreach ($words as $word) {
            $pages[$word->page][] = $word;
        }

        ksort($pages);

        return $pages;
    }

    /**
     * Tesseract lee manchas como «,» o «.» diminutos: se descartan las marcas sin letras ni números
     * de menos de la mitad del alto típico.
     *
     * @param  list<OcrWord>  $words
     * @return list<OcrWord>
     */
    private static function withoutNoise(array $words): array
    {
        $height = self::median(array_map(fn (OcrWord $w) => $w->height, $words));

        return array_values(array_filter(
            $words,
            fn (OcrWord $w) => preg_match('/[\pL\pN]/u', $w->text) || $w->height >= 0.5 * $height,
        ));
    }
}
