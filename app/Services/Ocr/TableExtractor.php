<?php

namespace App\Services\Ocr;

use Illuminate\Support\Str;

/**
 * Reconoce la tabla de ítems por su fila de encabezados (descripción, total y cantidad o precio): las
 * posiciones de los encabezados definen las columnas y cada palabra cae en la columna que contiene su
 * centro. Sin encabezado reconocible no se adivina (`null`). Pensado para fotos de teléfono
 * (docs/plan-pruebas-ocr.md): encabezados en varias líneas o mal leídos y descripciones que cruzan
 * columnas.
 */
final class TableExtractor
{
    private const NUMERIC = ['qty', 'price', 'total', 'discount'];

    /** Renglones que cierran la tabla. */
    private const STOP = '/^(sub ?total|neto|monto|iva|total|exento|son|impuesto|recargo|descuento global|observaciones?|referencias?|forma de pago|cuenta de cargos|tipo moneda|moneda)\b/';

    /** Palabras de encabezado para comparar en forma aproximada cuando el OCR las lee mal («santidad»). */
    private const FUZZY = [
        'qty' => ['cantidad'],
        'price' => ['precio', 'punitario'],
        'total' => ['total', 'monto', 'valor', 'importe', 'subtotal'],
        'desc' => ['descripcion', 'detalle', 'producto', 'articulo', 'concepto'],
        'code' => ['codigo'],
        'unit' => ['unidad'],
        'discount' => ['descuento'],
    ];

    /** Si un encabezado junta varias palabras con rol, manda la primera de esta lista. */
    private const PRIORITY = ['price', 'qty', 'discount', 'total', 'valor', 'desc', 'desc_abbr', 'item', 'code', 'unit', 'modifier'];

    /** @param  list<OcrLine>  $lines */
    public static function extract(array $lines): ?OcrTable
    {
        $pages = [];

        foreach ($lines as $line) {
            $pages[$line->page][] = $line;
        }

        $rows = [];
        $found = false;

        foreach ($pages as $pageLines) {
            $pageRows = self::page($pageLines);

            if ($pageRows !== null) {
                $found = true;
                array_push($rows, ...$pageRows);
            }
        }

        return $found ? new OcrTable($rows) : null;
    }

    /**
     * @param  list<OcrLine>  $lines
     * @return list<OcrRow>|null
     */
    private static function page(array $lines): ?array
    {
        $charWidth = self::charWidth($lines);

        foreach (array_keys($lines) as $index) {
            $columns = self::header($lines, $index, $charWidth);

            if ($columns === null) {
                continue;
            }

            // Encabezado en dos líneas: si la siguiente también completa uno (con esta encima), manda esa.
            while (isset($lines[$index + 1])
                && $lines[$index + 1]->centerY() - $lines[$index]->centerY() <= 2.5 * $lines[$index]->height()
                && ($next = self::header($lines, $index + 1, $charWidth)) !== null
                && count(array_filter(array_column($next, 'role'))) >= count(array_filter(array_column($columns, 'role')))) {
                [$index, $columns] = [$index + 1, $next];
            }

            return self::rows(array_slice($lines, $index + 1), $columns, $charWidth);
        }

        return null;
    }

    /**
     * Columnas del encabezado que termina en `$lines[$index]`, o `null` si no hay descripción, total y
     * cantidad o precio. Las dos líneas de arriba (si están cerca) aportan sus palabras de encabezado:
     * «Precio / Unitario / Neto» apilados forman una sola columna.
     *
     * @param  list<OcrLine>  $lines
     * @return list<array{role: string|null, left: float, right: float}>|null
     */
    private static function header(array $lines, int $index, float $charWidth): ?array
    {
        $bottom = $lines[$index];
        $words = array_map(fn (OcrWord $w) => [$w, self::wordRole(self::normalize($w->text))], $bottom->words);

        // El renglón de abajo debe ser de encabezado (no una fila de datos bajo él).
        if (count(array_filter(array_column($words, 1))) < 2) {
            return null;
        }

        for ($k = $index - 1; $k >= max(0, $index - 2); $k--) {
            if ($bottom->centerY() - $lines[$k]->centerY() > 3 * $bottom->height()) {
                break;
            }

            foreach ($lines[$k]->words as $word) {
                $role = self::wordRole(self::normalize($word->text));

                if ($role !== null) {
                    $words[] = [$word, $role];
                }
            }
        }

        usort($words, fn (array $a, array $b) => $a[0]->left <=> $b[0]->left);
        $groups = [];

        foreach ($words as [$word, $role]) {
            if (self::normalize($word->text) === '') {
                continue;
            }

            $last = array_key_last($groups);
            $lastRole = $last === null ? null : self::groupRole($groups[$last]['roles']);
            // Apilados («Precio» sobre «Unitario»): se solapan en buena parte, no solo en el borde.
            $overlaps = $last !== null && $groups[$last]['right'] - $word->left
                > 0.3 * min($word->width, $groups[$last]['right'] - $groups[$last]['left']);
            $close = $last !== null && $word->left - $groups[$last]['right'] < 2 * $charWidth;

            if ($overlaps || ($close && ($role === 'modifier' || $role === null || $lastRole === null))) {
                $groups[$last]['right'] = max($groups[$last]['right'], $word->right());
                $groups[$last]['roles'][] = $role;

                continue;
            }

            $groups[] = ['roles' => [$role], 'left' => $word->left, 'right' => $word->right()];
        }

        $columns = self::resolveRoles(array_map(fn (array $g) => [
            'role' => self::groupRole($g['roles']),
            'left' => $g['left'],
            'right' => $g['right'],
        ], $groups));
        $roles = array_column($columns, 'role');

        $complete = in_array('desc', $roles, true) && in_array('total', $roles, true)
            && (in_array('qty', $roles, true) || in_array('price', $roles, true));

        return $complete ? $columns : null;
    }

    /** @param  list<string|null>  $roles */
    private static function groupRole(array $roles): ?string
    {
        foreach (self::PRIORITY as $candidate) {
            if (in_array($candidate, $roles, true)) {
                return $candidate === 'modifier' ? 'price' : $candidate;
            }
        }

        return null;
    }

    private static function wordRole(string $word): ?string
    {
        if ($word === '') {
            return null;
        }

        $role = match (true) {
            (bool) preg_match('/^(cant|cdad|ctd|qty)/', $word) => 'qty',
            (bool) preg_match('/^(precio|p.{0,2}unit|pu$|valorunit)/', $word) => 'price',
            (bool) preg_match('/^(unitari|unit$)/', $word) => 'modifier',
            $word === 'valor' => 'valor',
            (bool) preg_match('/^(total|subtotal|monto|importe|neto$)/', $word) => 'total',
            (bool) preg_match('/^(descrip|detalle|glosa|producto|articulo|nombre|concepto)/', $word) => 'desc',
            (bool) preg_match('/^items?$/', $word) => 'item',
            $word === 'desc' => 'desc_abbr',
            (bool) preg_match('/^%?(dcto|dscto|descto|dsct|desct|descuento)%?$|^%desc$|^desc%$/', $word) => 'discount',
            (bool) preg_match('/^(codigo|cod$|sku|ref$)/', $word) => 'code',
            (bool) preg_match('/^(unidad|unid$|um$|un$|uni$|medida)/', $word) => 'unit',
            default => null,
        };

        if ($role !== null || mb_strlen($word) < 5) {
            return $role;
        }

        // Mal leída: «santidad» ≈ «cantidad», «proco» ≈ «precio».
        foreach (self::FUZZY as $candidate => $keywords) {
            foreach ($keywords as $keyword) {
                if (1 - levenshtein($word, $keyword) / max(strlen($word), strlen($keyword)) >= 0.65) {
                    return $candidate === 'total' && $keyword === 'valor' ? 'valor' : $candidate;
                }
            }
        }

        return null;
    }

    /**
     * «Item» y «Desc.» son descripción solo si no hay un encabezado más claro («Descripción»,
     * «Detalle»…); si lo hay, «Item» es el número de línea y «Desc.» el descuento. «Valor» es el
     * total. Puede haber varias columnas de precio; de las demás vale la primera (el total, la última).
     *
     * @param  list<array{role: string|null, left: float, right: float}>  $groups
     * @return list<array{role: string|null, left: float, right: float}>
     */
    private static function resolveRoles(array $groups): array
    {
        $roles = array_column($groups, 'role');
        $hasDesc = in_array('desc', $roles, true);
        $abbrIsDesc = ! $hasDesc && in_array('desc_abbr', $roles, true);

        foreach ($groups as &$group) {
            $group['role'] = match ($group['role']) {
                'valor' => 'total',
                'desc_abbr' => $hasDesc ? 'discount' : 'desc',
                'item' => $hasDesc || $abbrIsDesc ? null : 'desc',
                default => $group['role'],
            };
        }
        unset($group);

        $seen = [];
        $lastTotal = array_key_last(array_filter($groups, fn (array $g) => $g['role'] === 'total'));

        foreach ($groups as $i => &$group) {
            $role = $group['role'];

            if ($role === null || $role === 'price') {
                continue;
            }

            if ($role === 'total' ? $i !== $lastTotal : isset($seen[$role])) {
                $group['role'] = null;
            }

            $seen[$role] = true;
        }
        unset($group);

        return $groups;
    }

    /**
     * @param  list<OcrLine>  $lines  renglones bajo el encabezado.
     * @param  list<array{role: string|null, left: float, right: float}>  $columns
     * @return list<OcrRow>
     */
    private static function rows(array $lines, array $columns, float $charWidth): array
    {
        $boundaries = [];

        for ($i = 1; $i < count($columns); $i++) {
            $middle = ($columns[$i - 1]['right'] + $columns[$i]['left']) / 2;

            // La descripción va alineada a la izquierda y suele pasar de su encabezado: llega hasta
            // poco antes de la columna siguiente.
            $boundaries[] = $columns[$i - 1]['role'] === 'desc' ? max($middle, $columns[$i]['left'] - 1.5 * $charWidth) : $middle;
        }

        $hasDesc = in_array('desc', array_column($columns, 'role'), true);
        $lineHeight = LayoutBuilder::median(array_map(fn (OcrLine $l) => $l->height(), $lines)) ?: 1.0;

        /** @var list<array{cy: float, cells: array<int, list<string>>, extra: list<array{cy: float, text: string}>}> $numeric */
        $numeric = [];
        $descriptionOnly = [];

        foreach ($lines as $line) {
            $cells = [];
            $text = [];

            foreach (self::splitGlued($line->words) as $word) {
                $column = 0;

                while ($column < count($boundaries) && $word->centerX() > $boundaries[$column]) {
                    $column++;
                }

                // Una palabra con letras que no es un monto («100MHz», «consultar») es descripción.
                if (in_array($columns[$column]['role'], self::NUMERIC, true) && $hasDesc
                    && preg_match('/\pL/u', $word->text) && self::digits($word->text) === null) {
                    $column = (int) array_search('desc', array_column($columns, 'role'), true);
                }

                $cells[$column][] = $word->text;

                // En un renglón de descripción, el código del producto («1-OF31262») no es parte del nombre.
                if (! ($columns[$column]['role'] === 'code' && preg_match('/\d/', $word->text))) {
                    $text[] = $word->text;
                }
            }

            $byRole = self::byRole($cells, $columns);

            if (! isset($byRole['qty']) && preg_match(self::STOP, self::normalizeLine($line->plainText()))) {
                break;
            }

            $amounts = array_filter(array_map(
                fn (int $c) => self::amount(implode('', $cells[$c])),
                array_keys(array_filter($cells, fn ($_, int $c) => in_array($columns[$c]['role'], self::NUMERIC, true), ARRAY_FILTER_USE_BOTH)),
            ), fn (?float $a) => $a !== null);

            if (self::amount(implode('', $byRole['total'] ?? [])) !== null && count($amounts) >= 2) {
                $numeric[] = ['cy' => $line->centerY(), 'cells' => $cells, 'extra' => []];
            } elseif (count($amounts) <= 1 && preg_match_all('/\pL{2,}/u', $line->plainText()) >= 2) {
                // Renglón sin total: es descripción, aunque cruce columnas («PILA DURACELL…» bajo
                // cantidad y código) o traiga un número suelto («ALKALINA 2400»).
                $descriptionOnly[] = ['cy' => $line->centerY(), 'text' => implode(' ', $text)];
            }
        }

        // Cada renglón de descripción va a la fila con montos más cercana (encima o debajo; ante un
        // empate, la de arriba), si está a menos de 2,5 renglones.
        foreach ($descriptionOnly as $extra) {
            $nearest = null;

            foreach ($numeric as $i => $row) {
                if ($nearest === null || abs($row['cy'] - $extra['cy']) < abs($numeric[$nearest]['cy'] - $extra['cy'])) {
                    $nearest = $i;
                }
            }

            if ($nearest !== null && abs($numeric[$nearest]['cy'] - $extra['cy']) <= 2.5 * $lineHeight) {
                $numeric[$nearest]['extra'][] = $extra;
            }
        }

        return array_map(fn (array $row) => self::row($row, $columns), $numeric);
    }

    /**
     * @param  array<int, list<string>>  $cells
     * @param  list<array{role: string|null, left: float, right: float}>  $columns
     * @return array<string, list<string>>
     */
    private static function byRole(array $cells, array $columns): array
    {
        $byRole = [];

        foreach ($cells as $column => $words) {
            if ($columns[$column]['role'] !== null) {
                $byRole[$columns[$column]['role']] = [...$byRole[$columns[$column]['role']] ?? [], ...$words];
            }
        }

        return $byRole;
    }

    /**
     * @param  array{cy: float, cells: array<int, list<string>>, extra: list<array{cy: float, text: string}>}  $row
     * @param  list<array{role: string|null, left: float, right: float}>  $columns
     */
    private static function row(array $row, array $columns): OcrRow
    {
        $byRole = self::byRole($row['cells'], $columns);
        $parts = $row['extra'];
        $parts[] = ['cy' => $row['cy'], 'text' => implode(' ', $byRole['desc'] ?? [])];
        usort($parts, fn (array $a, array $b) => $a['cy'] <=> $b['cy']);

        $prices = [];
        $others = [];

        foreach ($row['cells'] as $column => $words) {
            $amount = self::amount(implode('', $words));

            if ($amount !== null && $columns[$column]['role'] === 'price') {
                $prices[] = $amount;
            } elseif ($amount !== null && $columns[$column]['role'] === null) {
                $others[] = $amount;
            }
        }

        $discount = implode('', $byRole['discount'] ?? []);
        $percent = str_contains($discount, '%');

        return new OcrRow(
            Str::squish(implode(' ', array_column($parts, 'text'))),
            self::quantity(implode('', $byRole['qty'] ?? [])),
            $prices,
            self::amount(implode('', $byRole['total'] ?? [])),
            $percent ? null : self::amount($discount),
            $percent ? self::amount(str_replace('%', '', $discount)) : null,
            $others,
        );
    }

    /**
     * Impresoras de matriz pegan la cantidad a la descripción («50,00GUANTES»): se separan cuando el
     * número trae decimales, para no partir «100MHz».
     *
     * @param  list<OcrWord>  $words
     * @return list<OcrWord>
     */
    private static function splitGlued(array $words): array
    {
        $out = [];

        foreach ($words as $word) {
            if (preg_match('/^(\d{1,4}[.,]\d{2,3})(\pL{3}.*)$/u', $word->text, $m)) {
                $share = $word->width * mb_strlen($m[1]) / mb_strlen($word->text);
                $out[] = new OcrWord($m[1], $word->left, $word->top, $share, $word->height, $word->page);
                $out[] = new OcrWord($m[2], $word->left + $share, $word->top, $word->width - $share, $word->height, $word->page);

                continue;
            }

            $out[] = $word;
        }

        return $out;
    }

    /** Montos chilenos: «1.250.000», «$180.000», «3.990,00»; corrige O→0, l→1, S→5, B→8. */
    public static function amount(string $cell): ?float
    {
        $value = self::digits($cell);

        if ($value === null) {
            return null;
        }

        if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?$/', $value) || preg_match('/^\d+(?:,\d{1,2})?$/', $value)) {
            return (float) str_replace(['.', ','], ['', '.'], $value);
        }

        if (preg_match('/^\d{1,3}(?:,\d{3})+$/', $value)) {
            return (float) str_replace(',', '', $value);
        }

        return null;
    }

    /** Cantidad entera: «5», «10», «2,00». */
    public static function quantity(string $cell): ?int
    {
        $value = self::digits($cell);

        return $value !== null && preg_match('/^(\d+)(?:[.,]0{1,3})?$/', $value, $m) ? (int) $m[1] : null;
    }

    private static function digits(string $cell): ?string
    {
        $value = preg_replace('/[\s$]/u', '', $cell) ?? '';

        // Solo dígitos o letras que el OCR confunde con dígitos; una «l» o «I» sola es un 1.
        if (! preg_match('/^[\dOolI|SB.,%]+$/', $value) || ! preg_match('/[\dlI|]/', $value)) {
            return null;
        }

        return strtr($value, ['O' => '0', 'o' => '0', 'l' => '1', 'I' => '1', '|' => '1', 'S' => '5', 'B' => '8']);
    }

    /** @param  list<OcrLine>  $lines */
    private static function charWidth(array $lines): float
    {
        $widths = [];

        foreach ($lines as $line) {
            foreach ($line->words as $word) {
                if (mb_strlen($word->text) >= 2) {
                    $widths[] = $word->width / mb_strlen($word->text);
                }
            }
        }

        return LayoutBuilder::median($widths);
    }

    /** «Cant.» → «cant», «Descripción» → «descripcion», «%Dcto» → «%dcto». */
    private static function normalize(string $word): string
    {
        return (string) preg_replace('/[^a-z0-9%]/', '', Str::lower(Str::ascii($word)));
    }

    private static function normalizeLine(string $text): string
    {
        return Str::of($text)->ascii()->lower()->replaceMatches('/[^a-z0-9%]+/', ' ')->squish()->value();
    }
}
