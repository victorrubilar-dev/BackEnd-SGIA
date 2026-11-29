<?php

namespace App\Services;

use App\Models\Supplier;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Reconoce al emisor de un documento entre los proveedores registrados (docs/plan-pruebas-ocr.md):
 * primero por RUT, que es lo más legible y no se repite, y si no, por nombre. Tolera errores típicos
 * del OCR, pero ante dos candidatos igual de buenos no elige.
 */
class SupplierDetector
{
    /** Palabras comunes en nombres de empresa o en cualquier factura: no sirven de palabra clave. */
    private const GENERIC = ['electronica', 'electronico', 'electricos', 'comercial', 'comercializadora', 'servicios', 'tecnicos',
        'tecnica', 'sociedad', 'inversiones', 'tecnologia', 'tecnologias', 'chile', 'importadora', 'distribuidora',
        'ingenieria', 'industrial', 'soluciones', 'sistemas', 'compania', 'empresa', 'limitada', 'factura', 'santiago', 'temuco'];

    /** Formas jurídicas que no ayudan a distinguir proveedores. */
    private const LEGAL = '/\b(soc|sociedad|spa|ltda|limitada|sa|s a|eirl|e i r l|cia|y cia)\b/';

    public function detect(string $text): ?Supplier
    {
        if (trim($text) === '') {
            return null;
        }

        $suppliers = Supplier::query()->where('is_active', true)->get();

        return $this->byRut($text, $suppliers) ?? $this->byName($text, $suppliers);
    }

    /**
     * RUT con guion y dígito verificador («77.929.326-2», «76088347-6»), o sin guion en una línea
     * rotulada «RUT». Un dígito distinto se acepta siempre; dos, solo en una línea rotulada.
     *
     * @param  Collection<int, Supplier>  $suppliers
     */
    private function byRut(string $text, Collection $suppliers): ?Supplier
    {
        $known = $suppliers->filter(fn (Supplier $s) => filled($s->rut))
            ->mapWithKeys(fn (Supplier $s) => [$s->id => self::normalizeRut((string) $s->rut)]);
        $best = null;

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            // «R.U.T.», «RUT», y lo que deja el OCR: «A.UT», «Ru».
            $labelled = (bool) preg_match('/U\.?\s?T\b|\bRUT\b|\bRu\b/iu', $line);
            preg_match_all('/(?<![\d.])(\d{1,2}[.,\s]?\d{3}[.,\s]?\d{3})\s?[-‐–:]\s?([\dkK])\b|(?<![\d.])(\d{8,9})(?![\d.])/u', $line, $matches, PREG_SET_ORDER);

            foreach ($matches as $m) {
                $dashed = ($m[1] ?? '') !== '';
                $candidate = $dashed ? self::normalizeRut($m[1].$m[2]) : self::normalizeRut($m[3]);

                if (! $dashed && ! $labelled) {
                    continue;
                }

                foreach ($known as $id => $rut) {
                    $distance = levenshtein($candidate, $rut);

                    if ($distance <= ($labelled ? 2 : 1) && ($best === null || $distance < $best['distance'])) {
                        $best = ['id' => $id, 'distance' => $distance, 'tied' => false];
                    } elseif ($best !== null && $distance === $best['distance'] && $id !== $best['id']) {
                        $best['tied'] = true;
                    }
                }
            }
        }

        return $best === null || $best['tied'] ? null : $suppliers->firstWhere('id', $best['id']);
    }

    /**
     * Nombre sin forma jurídica dentro del texto; si no aparece tal cual, la palabra más larga del
     * nombre dentro de otra (el dominio de un correo: «mgonzalez@arbolvisual.cl») o una palabra que se
     * le parezca al menos un 75 % («DEJNVERSIONES» ≈ «inversiones»).
     *
     * @param  Collection<int, Supplier>  $suppliers
     */
    private function byName(string $text, Collection $suppliers): ?Supplier
    {
        $haystack = self::normalize($text);
        $tokens = array_unique(array_filter(explode(' ', $haystack), fn (string $t) => mb_strlen($t) >= 5));
        $scores = [];
        $cores = $suppliers->mapWithKeys(fn (Supplier $s) => [
            $s->id => Str::squish((string) preg_replace(self::LEGAL, ' ', self::normalize((string) $s->name))),
        ]);

        foreach ($suppliers as $supplier) {
            $core = $cores[$supplier->id];

            if (mb_strlen($core) < 4) {
                continue;
            }

            if (str_contains(" {$haystack} ", " {$core} ")) {
                $scores[$supplier->id] = 1.0;

                continue;
            }

            // Palabra clave: la más larga que no sea genérica ni aparezca en otro proveedor.
            $others = ' '.$cores->except([$supplier->id])->implode(' ').' ';
            $words = array_values(array_filter(
                explode(' ', $core),
                fn (string $w) => mb_strlen($w) >= 6 && ! in_array($w, self::GENERIC, true) && ! str_contains($others, " {$w} "),
            ));
            usort($words, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
            $key = $words[0] ?? null;

            if ($key === null) {
                continue;
            }

            foreach ($tokens as $token) {
                if (mb_strlen($key) >= 8 && str_contains($token, $key)) {
                    $scores[$supplier->id] = max($scores[$supplier->id] ?? 0, 0.9);

                    continue;
                }

                $ratio = 1 - levenshtein($key, $token) / max(mb_strlen($key), mb_strlen($token));

                if ($ratio >= 0.75) {
                    $scores[$supplier->id] = max($scores[$supplier->id] ?? 0, $ratio);
                }
            }
        }

        arsort($scores);
        $ids = array_keys($scores);

        if ($ids === [] || (count($ids) > 1 && $scores[$ids[0]] === $scores[$ids[1]])) {
            return null;
        }

        return $suppliers->firstWhere('id', $ids[0]);
    }

    /** «77.929.326-2» → «779293262»; la K del dígito verificador en mayúscula. */
    public static function normalizeRut(string $rut): string
    {
        return strtoupper((string) preg_replace('/[^0-9kK]/', '', $rut));
    }

    private static function normalize(string $text): string
    {
        return Str::of($text)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->squish()->value();
    }
}
