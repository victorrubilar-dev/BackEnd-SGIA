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
            $pageWords = self::deskew(self::clipWide(self::withoutNoise($pageWords)));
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

    /**
     * Endereza una foto girada: prueba inclinaciones entre −5° y 5° y se queda con la que más
     * concentra los centros de las palabras en renglones (perfil de proyección). Corrige solo la
     * altura (`top`), que es lo que usa el agrupamiento; para ángulos chicos basta.
     *
     * @param  list<OcrWord>  $words
     * @return list<OcrWord>
     */
    public static function deskew(array $words): array
    {
        $slope = self::slope($words);

        if ($slope === 0.0) {
            return $words;
        }

        return array_map(fn (OcrWord $w) => new OcrWord(
            $w->text, $w->left, $w->top - $w->centerX() * $slope, $w->width, $w->height, $w->page,
        ), $words);
    }

    /** @param  list<OcrWord>  $words */
    public static function slope(array $words): float
    {
        if (count($words) < 10) {
            return 0.0;
        }

        $bin = max(self::median(array_map(fn (OcrWord $w) => $w->height, $words)) / 2, 0.5);
        $score = function (float $slope) use ($words, $bin): float {
            $bins = [];

            foreach ($words as $w) {
                $key = (int) floor(($w->centerY() - $w->centerX() * $slope) / $bin);
                $bins[$key] = ($bins[$key] ?? 0) + 1;
            }

            return array_sum(array_map(fn (int $n) => $n * $n, $bins));
        };

        [$best, $bestScore] = [0.0, $score(0.0)];

        for ($degrees = -5.0; $degrees <= 5.0; $degrees += 0.2) {
            $slope = tan(deg2rad($degrees));
            $value = $score($slope);

            // Solo se endereza si concentra claramente más que sin girar.
            if ($value > $bestScore * 1.03) {
                [$best, $bestScore] = [$slope, $value];
            }
        }

        return $best;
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
     * A veces Tesseract (`--psm 11`) le da a una palabra una caja que tapa las siguientes («/Codigo»
     * sobre «Descripcion»): si mide más de 2,5 veces lo esperado para su largo, se recorta.
     *
     * @param  list<OcrWord>  $words
     * @return list<OcrWord>
     */
    private static function clipWide(array $words): array
    {
        $charWidth = self::median(array_values(array_filter(array_map(
            fn (OcrWord $w) => mb_strlen($w->text) >= 2 ? $w->width / mb_strlen($w->text) : null,
            $words,
        ))));

        return array_map(function (OcrWord $w) use ($charWidth) {
            $expected = mb_strlen($w->text) * $charWidth;

            return $charWidth > 0 && $w->width > 2.5 * $expected
                ? new OcrWord($w->text, $w->left, $w->top, $expected, $w->height, $w->page)
                : $w;
        }, $words);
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
