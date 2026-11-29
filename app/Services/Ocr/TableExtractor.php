<?php

namespace App\Services\Ocr;

use Illuminate\Support\Str;

/**
 * Reconoce la tabla de ítems por su fila de encabezados (cantidad, descripción, precio y total):
 * las posiciones de los encabezados definen las columnas y cada palabra cae en la columna que
 * contiene su centro. Sin encabezado reconocible no se adivina (`null`).
 */
final class TableExtractor
{
    private const NUMERIC = ['qty', 'price', 'total', 'discount'];

    /** Renglones que cierran la tabla. */
    private const STOP = '/^(sub ?total|neto|monto|iva|total|exento|son|impuesto|recargo|descuento global|observaciones?)\b/';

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

        foreach ($lines as $index => $line) {
            $columns = self::header($line, $charWidth);

            if ($columns !== null) {
                return self::rows(array_slice($lines, $index + 1), $columns, $charWidth);
            }
        }

        return null;
    }

    /**
     * Columnas del encabezado o `null` si el renglón no tiene cantidad, descripción, precio y total.
     *
     * @return list<array{role: string|null, left: float, right: float}>|null
     */
    private static function header(OcrLine $line, float $charWidth): ?array
    {
        $groups = [];

        foreach ($line->words as $word) {
            $normalized = self::normalize($word->text);

            if ($normalized === '') {
                continue;
            }

            $role = self::wordRole($normalized);
            $last = array_key_last($groups);
            $close = $last !== null && $word->left - $groups[$last]['right'] < 2 * $charWidth;

            // «Precio Unitario», «P. Unit.», «Valor Unit.»: palabras juntas forman un solo encabezado.
            if ($close && ($role === 'modifier' || $role === null || $groups[$last]['role'] === null)) {
                $groups[$last]['right'] = $word->right();
                $groups[$last]['role'] = match (true) {
                    $role === 'modifier' => in_array($groups[$last]['role'], ['price', 'valor', null], true) ? 'price' : $groups[$last]['role'],
                    $groups[$last]['role'] === null => $role,
                    default => $groups[$last]['role'],
                };

                continue;
            }

            $groups[] = ['role' => $role === 'modifier' ? null : $role, 'left' => $word->left, 'right' => $word->right()];
        }

        $groups = self::resolveRoles($groups);
        $roles = array_column($groups, 'role');

        return array_diff(['qty', 'desc', 'price', 'total'], $roles) === [] ? $groups : null;
    }

    private static function wordRole(string $word): ?string
    {
        return match (true) {
            in_array($word, ['cant', 'cantidad', 'cdad', 'qty', 'ctd'], true) => 'qty',
            in_array($word, ['precio', 'punit', 'preciounit', 'pu'], true) => 'price',
            in_array($word, ['unitario', 'unitaria', 'unit'], true) => 'modifier',
            $word === 'valor' => 'valor',
            in_array($word, ['total', 'subtotal', 'monto', 'importe', 'neto'], true) => 'total',
            in_array($word, ['descripcion', 'detalle', 'glosa', 'producto', 'articulo', 'nombre', 'concepto'], true) => 'desc',
            in_array($word, ['item', 'items'], true) => 'item',
            $word === 'desc' => 'desc_abbr',
            in_array($word, ['dcto', 'dscto', 'descto', 'dsct', 'desct', 'descuento', 'desc%', '%desc', 'dcto%', '%dcto'], true) => 'discount',
            in_array($word, ['codigo', 'cod', 'sku', 'ref'], true) => 'code',
            in_array($word, ['unidad', 'unid', 'um', 'un', 'medida'], true) => 'unit',
            default => null,
        };
    }

    /**
     * «Item» y «Desc.» son descripción solo si no hay un encabezado más claro («Descripción»,
     * «Detalle»…); si lo hay, «Item» es el número de línea y «Desc.» el descuento. «Valor» solo es
     * el total. Con encabezados repetidos vale el primero (el total, el último).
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

            if ($role === null) {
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

        /** @var list<array{cy: float, cells: array<string, list<string>>, extra: list<array{cy: float, text: string}>}> $numeric */
        $numeric = [];
        $descriptionOnly = [];

        foreach ($lines as $line) {
            $cells = [];

            foreach ($line->words as $word) {
                $column = 0;

                while ($column < count($boundaries) && $word->centerX() > $boundaries[$column]) {
                    $column++;
                }

                $role = $columns[$column]['role'];

                // Una palabra con letras que no es un monto («100MHz», «consultar») es parte de la descripción.
                if (in_array($role, self::NUMERIC, true) && preg_match('/\pL/u', $word->text) && self::digits($word->text) === null) {
                    $role = 'desc';
                }

                if ($role !== null) {
                    $cells[$role][] = $word->text;
                }
            }

            $hasNumbers = array_intersect(self::NUMERIC, array_keys($cells)) !== [];

            if (! isset($cells['qty']) && preg_match(self::STOP, self::normalizeLine($line->plainText()))) {
                break;
            }

            if ($hasNumbers) {
                $numeric[] = ['cy' => $line->centerY(), 'cells' => $cells, 'extra' => []];
            } elseif (isset($cells['desc'])) {
                $descriptionOnly[] = ['cy' => $line->centerY(), 'text' => implode(' ', $cells['desc'])];
            }
        }

        // Descripción en varias líneas: cada renglón sin números va a la fila con números más cercana
        // (encima o debajo; ante un empate, la de arriba).
        foreach ($descriptionOnly as $extra) {
            $nearest = null;

            foreach ($numeric as $i => $row) {
                if ($nearest === null || abs($row['cy'] - $extra['cy']) < abs($numeric[$nearest]['cy'] - $extra['cy'])) {
                    $nearest = $i;
                }
            }

            if ($nearest !== null) {
                $numeric[$nearest]['extra'][] = ['cy' => $extra['cy'], 'text' => $extra['text']];
            }
        }

        return array_map(fn (array $row) => self::row($row), $numeric);
    }

    /** @param  array{cy: float, cells: array<string, list<string>>, extra: list<array{cy: float, text: string}>}  $row */
    private static function row(array $row): OcrRow
    {
        $parts = $row['extra'];
        $parts[] = ['cy' => $row['cy'], 'text' => implode(' ', $row['cells']['desc'] ?? [])];
        usort($parts, fn (array $a, array $b) => $a['cy'] <=> $b['cy']);

        $cell = fn (string $role) => implode('', $row['cells'][$role] ?? []);
        $discount = $cell('discount');
        $percent = str_contains($discount, '%');

        return new OcrRow(
            Str::squish(implode(' ', array_column($parts, 'text'))),
            self::quantity($cell('qty')),
            self::amount($cell('price')),
            self::amount($cell('total')),
            $percent ? null : self::amount($discount),
            $percent ? self::amount(str_replace('%', '', $discount)) : null,
        );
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
