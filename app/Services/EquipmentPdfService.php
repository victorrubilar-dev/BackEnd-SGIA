<?php

namespace App\Services;

use App\Models\EquipmentUnit;
use App\Models\IncidentReport;
use App\Models\Loan;
use App\Models\MaintenanceRecord;
use App\Models\Product;
use App\Models\User;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Genera los PDF del módulo FU-05 (fichas técnicas de equipos y
 * descarga de informes de novedades asociados a cada equipo).
 */
class EquipmentPdfService
{
    /**
     * Fichas técnicas de todas las unidades del producto (formulario INACAP, una hoja por unidad). Un producto sin
     * unidades sale en una sola hoja sin serie.
     */
    public function technicalSheet(Product $product): string
    {
        // shortcut: tope de 200 hojas por PDF; paginar si un producto supera esas unidades.
        $units = $product->units()->orderBy('id')->limit(200)->get();

        return $this->inacapSheets($product, $units->isEmpty() ? [null] : $units->all());
    }

    /**
     * Listado de informes de novedades del equipo en PDF.
     *
     * @param  Collection<int, IncidentReport>  $reports
     */
    public function reportsList(Product $product, Collection $reports, ?EquipmentUnit $unit = null): string
    {
        $product->loadMissing(['supplier', 'cajon.location', 'location']);

        return $this->render(view('equipment.reports', [
            'product' => $product,
            'reports' => $reports,
            'unit' => $unit,
        ]));
    }

    /**
     * Informe de novedades del docente: formulario con las casillas marcadas, foto y firma.
     */
    public function incidentReport(IncidentReport $report): string
    {
        return $this->render(view('incidents.report', [
            'report' => $report,
            'signature' => $this->imageDataUri($report->signature_path, 'image/png'),
            'photo' => $this->imageDataUri($report->evidence_photo_path),
        ]));
    }

    private function imageDataUri(?string $path, ?string $mime = null): ?string
    {
        $disk = Storage::disk('local');

        // dompdf necesita la extensión GD para incrustar PNG/JPG; sin ella el PDF omite las imágenes.
        if (! extension_loaded('gd') || ! $path || ! $disk->exists($path)) {
            return null;
        }

        return 'data:'.($mime ?? $disk->mimeType($path) ?: 'image/jpeg').';base64,'.base64_encode((string) $disk->get($path));
    }

    /**
     * Hoja de vida de una unidad: producto, ubicación, mantenciones, documentos vigentes, préstamos e informes.
     */
    public function unitTechnicalSheet(EquipmentUnit $unit, ?User $viewer = null): string
    {
        return $this->render($this->unitTechnicalSheetView($unit, $viewer));
    }

    /**
     * Vista de la hoja de vida con sus relaciones cargadas (sin renderizar a PDF). Si se indica
     * `$viewer`, el historial de préstamos solo incluye los que ese usuario puede ver por pañol,
     * y los informes, los que puede ver según `IncidentReportPolicy`.
     */
    public function unitTechnicalSheetView(EquipmentUnit $unit, ?User $viewer = null): View
    {
        $unit->load([
            'product.category',
            'cajon.location.storeroom',
            'parentUnit.product',
            'components' => fn ($q) => $q->with('product')->orderBy('code'),
            'supplyHistory' => fn ($q) => $q->with('product')->orderBy('created_at')->orderBy('id'),
            'loanItems.loan',
            'maintenanceRecords' => fn ($q) => $q->with('externalSupplier')->orderBy('started_at')->orderBy('id'),
            'maintenanceDocuments' => fn ($q) => $q->current()->orderBy('document_type'),
            'incidentReports' => fn ($q) => $this->visibleReports($q, $viewer),
        ]);

        $storeroomId = $viewer?->loanStoreroomId();

        if ($storeroomId !== null) {
            $unit->setRelation('loanItems', $unit->loanItems()
                ->whereHas('loan', fn ($loan) => $loan->where('storeroom_id', $storeroomId))
                ->with('loan')
                ->get());
        }

        return view('equipment.unit-technical-sheet', [
            'unit' => $unit,
            'photo' => $this->imageDataUri($unit->product?->photo_path),
            'ownReportsOnly' => $viewer !== null && ! $viewer->can('viewAny', IncidentReport::class),
        ]);
    }

    /**
     * Ficha técnica de una unidad: «Ficha de registro de mantenimiento de equipo» de INACAP.
     */
    public function unitMaintenanceSheet(EquipmentUnit $unit): string
    {
        return $this->inacapSheets($unit->product, [$unit]);
    }

    /**
     * Formulario INACAP (resources/views/equipment/technical-sheet.blade.php): mantenciones finalizadas (preventiva y
     * calibración o correctiva) y la fecha de la solicitud en curso de cada unidad.
     *
     * @param  array<int, EquipmentUnit|null>  $units
     */
    private function inacapSheets(Product $product, array $units): string
    {
        $product->loadMissing(['category', 'cajon.location.storeroom', 'location.storeroom']);
        $loaded = new EloquentCollection(array_filter($units));
        $loaded->load(['cajon.location.storeroom', 'maintenanceRecords' => fn ($q) => $q->with('externalSupplier')
            ->whereIn('status', [MaintenanceRecord::STATUS_FINISHED, MaintenanceRecord::STATUS_IN_PROGRESS])
            ->orderBy('finished_at')->orderBy('id')]);
        $logo = resource_path('images/inacap-logo.png');

        return $this->render(view('equipment.technical-sheet', [
            'product' => $product,
            'units' => $units,
            // dompdf necesita GD para el PNG; sin ella la ficha sale sin logo.
            'logo' => extension_loaded('gd') ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logo)) : null,
        ]), 'Letter', 'portrait', false);
    }

    /**
     * Personal de atención: todos los informes. Resto de usuarios: solo los que reportaron.
     *
     * @template TParent of Product|EquipmentUnit
     *
     * @param  HasMany<IncidentReport, TParent>  $reports
     * @return HasMany<IncidentReport, TParent>
     */
    private function visibleReports(HasMany $reports, ?User $viewer): HasMany
    {
        if ($viewer === null || $viewer->can('viewAny', IncidentReport::class)) {
            return $reports;
        }

        return $reports->where('reported_by', $viewer->id);
    }

    /**
     * Historial de préstamos en PDF (A4 horizontal), con el rango de fechas filtrado.
     *
     * @param  Collection<int, Loan>  $loans
     */
    public function loansReport(Collection $loans, ?string $from, ?string $to): string
    {
        // A4 horizontal: diez columnas sin cortar códigos ni fechas.
        return $this->render(view('loans.report', [
            'loans' => $loans,
            'from' => $from,
            'to' => $to,
        ]), 'A4', 'landscape');
    }

    /**
     * Etiqueta de 50x30 mm (impresora térmica): código de barras y código en texto (insumo o unidad).
     */
    public function label(string $code, BarcodeService $barcodes, bool $portrait = false): string
    {
        return $this->render(view('products.label', [
            'code' => $code,
            'portrait' => $portrait,
            // SVG en base64: DomPDF no lee el data URI sin base64 que usa el fallback sin GD.
            'barcodeUri' => 'data:image/svg+xml;base64,'.base64_encode($barcodes->generateSvg($code)),
        ]), $portrait ? [0, 0, 85.04, 141.73] : [0, 0, 141.73, 85.04], 'portrait', false);
    }

    /**
     * Respuesta HTTP de descarga para un PDF ya generado.
     *
     * @return Response
     */
    public function download(string $pdf, string $filename)
    {
        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Length' => strlen($pdf),
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }

    /** Gris secundario de la web (#5F5B53) para el número de página. */
    private const MUTED_RGB = [0.373, 0.357, 0.325];

    /**
     * Renderiza una vista HTML a PDF con las fuentes de la web (docs/pdf-estilo-trazo.md): Geist desde
     * `resources/fonts` (solo esa carpeta es legible), métricas en caché en `storage/fonts` y subconjunto de
     * glifos para que el archivo pese poco. Con `$pageNumbers`, «Página N de M» abajo a la derecha de cada hoja.
     */
    private function render(View $view, array|string $paper = 'A4', string $orientation = 'portrait', bool $pageNumbers = true): string
    {
        $fontCache = storage_path('fonts');
        if (! is_dir($fontCache)) {
            mkdir($fontCache, 0775, true);
        }

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isFontSubsettingEnabled', true);
        // Geist declara 1.35 em de alto y DomPDF lo multiplica por 1.1 (y no baja de eso con line-height): con 0.9
        // las líneas quedan a ~1.2, como en la web.
        $options->set('fontHeightRatio', 0.9);
        $options->setChroot([resource_path('fonts')]);
        $options->setFontDir($fontCache);
        $options->setFontCache($fontCache);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($view->render());
        $dompdf->setPaper($paper, $orientation);
        $dompdf->render();

        if ($pageNumbers) {
            $canvas = $dompdf->getCanvas();
            $metrics = $dompdf->getFontMetrics();
            $font = $metrics->getFont('Geist') ?? $metrics->getFont('DejaVu Sans');
            $width = $canvas->get_width();
            $height = $canvas->get_height();
            // Misma línea que el pie de la vista (.doc-foot): margen derecho de 15 mm, a la altura de su texto.
            $canvas->page_script(function (int $page, int $pages, $canvas, $fontMetrics) use ($font, $width, $height) {
                $text = "Página {$page} de {$pages}";
                $textWidth = $fontMetrics->getTextWidth($text, $font, 7);
                $canvas->text($width - 42.52 - $textWidth, $height - 42.2, $text, $font, 7, self::MUTED_RGB);
            });
        }

        return $dompdf->output();
    }
}
