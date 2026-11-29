<?php

namespace App\Services\Ocr;

/** Resultado del lector local: texto con columnas alineadas y, si se reconoció, la tabla de ítems. */
final readonly class OcrLayout
{
    public function __construct(public string $text, public ?OcrTable $table = null) {}

    /** Desde la salida de Tesseract o pdftotext. Si no es TSV, se toma como texto plano. */
    public static function fromOutput(string $output): self
    {
        $words = TsvReader::parse($output);

        if ($words === null) {
            return new self($output);
        }

        $lines = LayoutBuilder::lines($words);

        return new self(LayoutBuilder::text($lines), TableExtractor::extract($lines));
    }

    /** Une las páginas rasterizadas de un PDF escaneado. */
    public static function merge(self ...$layouts): self
    {
        $rows = array_merge(...array_map(fn (self $l) => $l->table->rows ?? [], $layouts));

        return new self(
            implode("\n", array_map(fn (self $l) => $l->text, $layouts)),
            $rows === [] ? null : new OcrTable($rows),
        );
    }
}
