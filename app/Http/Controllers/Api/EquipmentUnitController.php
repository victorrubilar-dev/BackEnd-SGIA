<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AttachEquipmentUnitComponentsRequest;
use App\Http\Requests\AttachScaleModelSupplyRequest;
use App\Http\Requests\Export\ExportEquipmentUnitsRequest;
use App\Http\Requests\RemoveScaleModelSupplyRequest;
use App\Http\Requests\StoreEquipmentUnitRequest;
use App\Http\Requests\UpdateEquipmentUnitRequest;
use App\Http\Requests\UpdateEquipmentUnitStatusRequest;
use App\Http\Resources\EquipmentUnitResource;
use App\Models\EquipmentUnit;
use App\Models\Product;
use App\Models\ScaleModelSupply;
use App\Reports\EquipmentUnitsReport;
use App\Reports\ReportExporter;
use App\Services\BarcodeService;
use App\Services\EquipmentPdfService;
use App\Services\EquipmentUnitService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class EquipmentUnitController extends Controller
{
    /** Relaciones de listado (evita N+1). */
    private const LIST_RELATIONS = ['product', 'cajon.location.storeroom', 'parentUnit'];

    /**
     * GET /api/products/{product}/units
     */
    public function indexForProduct(Request $request, Product $product, EquipmentUnitService $units): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', EquipmentUnit::class);

        $query = $units->applyFilters($product->units()->with(self::LIST_RELATIONS)->getQuery(), $request);

        return EquipmentUnitResource::collection($query->orderBy('id')->paginate($this->perPage($request)));
    }

    /**
     * POST /api/products/{product}/units
     */
    public function storeForProduct(StoreEquipmentUnitRequest $request, Product $product, EquipmentUnitService $units): JsonResponse
    {
        $created = $units->createUnits(
            $product,
            $request->integer('count', 1),
            $request->safe()->only(['cajon_id', 'code', 'serial_number', 'codigo_activo']),
            $request->user()?->id,
            array_values($request->input('serial_numbers', []))
        );

        $created = (new EloquentCollection($created->all()))->load(self::LIST_RELATIONS);

        if (! $request->has('count')) {
            return (new EquipmentUnitResource($created->first()))->response()->setStatusCode(201);
        }

        return EquipmentUnitResource::collection($created)->response()->setStatusCode(201);
    }

    /**
     * GET /api/equipment-units/export: reporte Excel con los filtros del listado (docs/reportes-excel.md).
     */
    public function export(ExportEquipmentUnitsRequest $request, EquipmentUnitService $units, ReportExporter $exporter): Response|JsonResponse
    {
        return $exporter->respond(new EquipmentUnitsReport($request, $units), $request);
    }

    /**
     * GET /api/equipment-units
     */
    public function index(Request $request, EquipmentUnitService $units): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', EquipmentUnit::class);

        $query = $units->applyFilters(EquipmentUnit::with(self::LIST_RELATIONS), $request);

        return EquipmentUnitResource::collection($query->orderBy('id')->paginate($this->perPage($request)));
    }

    /**
     * GET /api/equipment-units/by-code/{code}: sin distinguir mayúsculas (como `/cajones/by-code`).
     */
    public function byCode(string $code): EquipmentUnitResource
    {
        Gate::authorize('viewAny', EquipmentUnit::class);

        return new EquipmentUnitResource($this->loadDetail(EquipmentUnit::whereRaw('upper(code) = ?', [mb_strtoupper(trim($code))])->visibleTo(request()->user())->firstOrFail()));
    }

    /**
     * GET /api/equipment-units/{equipmentUnit}
     */
    public function show(EquipmentUnit $equipmentUnit): EquipmentUnitResource
    {
        Gate::authorize('view', $equipmentUnit);

        return new EquipmentUnitResource($this->loadDetail($equipmentUnit));
    }

    /**
     * PATCH /api/equipment-units/{equipmentUnit}
     */
    public function update(UpdateEquipmentUnitRequest $request, EquipmentUnit $equipmentUnit, EquipmentUnitService $units): EquipmentUnitResource
    {
        DB::transaction(function () use ($request, $equipmentUnit, $units) {
            $equipmentUnit->update($request->safe()->except('codigo_activo') + ['updated_by' => $request->user()?->id]);

            // Los equipos montados en una maqueta la siguen de cajón.
            if ($equipmentUnit->wasChanged('cajon_id')) {
                $equipmentUnit->components()->update(['cajon_id' => $equipmentUnit->cajon_id, 'updated_by' => $request->user()?->id]);
            }

            // Solo si viene en la petición: omitirlo no lo toca.
            if ($request->has('codigo_activo')) {
                $units->assignAssetCode($equipmentUnit, $request->validated('codigo_activo'));
            }
        });

        return new EquipmentUnitResource($this->loadDetail($equipmentUnit));
    }

    /**
     * PATCH /api/equipment-units/{equipmentUnit}/status
     */
    public function updateStatus(UpdateEquipmentUnitStatusRequest $request, EquipmentUnit $equipmentUnit, EquipmentUnitService $units): EquipmentUnitResource
    {
        $units->changeStatus($equipmentUnit, $request->string('status')->toString(), $request->user()?->id);

        return new EquipmentUnitResource($this->loadDetail($equipmentUnit));
    }

    /**
     * DELETE /api/equipment-units/{equipmentUnit}
     */
    public function destroy(EquipmentUnit $equipmentUnit, EquipmentUnitService $units): Response|JsonResponse
    {
        Gate::authorize('delete', $equipmentUnit);

        if ($units->hasHistory($equipmentUnit)) {
            return $this->unprocessable('La unidad tiene préstamos, mantenciones o informes, o está prestada; dala de baja en su lugar.', 'equipment_unit');
        }

        if ($equipmentUnit->parent_unit_id !== null || $equipmentUnit->components()->exists()
            || ScaleModelSupply::where('equipment_unit_id', $equipmentUnit->id)->exists()) {
            return $this->unprocessable('La unidad está montada en una maqueta o tiene (o tuvo) equipos o insumos; dala de baja en su lugar.', 'equipment_unit');
        }

        $product = $equipmentUnit->product;
        $equipmentUnit->delete();
        $units->syncProductCounters($product);

        return response()->noContent();
    }

    /**
     * Monta equipos disponibles en una unidad de maqueta.
     * POST /api/equipment-units/{equipmentUnit}/components
     */
    public function attachComponents(AttachEquipmentUnitComponentsRequest $request, EquipmentUnit $equipmentUnit, EquipmentUnitService $units): EquipmentUnitResource
    {
        $units->attachComponents($equipmentUnit, $request->validated('unit_ids'), $request->user()?->id);

        return new EquipmentUnitResource($this->loadDetail($equipmentUnit));
    }

    /**
     * Quita un equipo de la maqueta; queda disponible en el cajón de la maqueta.
     * DELETE /api/equipment-units/{equipmentUnit}/components/{component}
     */
    public function detachComponent(Request $request, EquipmentUnit $equipmentUnit, EquipmentUnit $component, EquipmentUnitService $units): EquipmentUnitResource
    {
        Gate::authorize('update', $equipmentUnit);

        $units->detachComponent($equipmentUnit, $component, $request->user()?->id);

        return new EquipmentUnitResource($this->loadDetail($equipmentUnit));
    }

    /**
     * Usa un insumo en una unidad de maqueta (se descuenta de su stock).
     * POST /api/equipment-units/{equipmentUnit}/supplies
     */
    public function attachSupply(AttachScaleModelSupplyRequest $request, EquipmentUnit $equipmentUnit, EquipmentUnitService $units): EquipmentUnitResource
    {
        $units->attachSupply($equipmentUnit, $request->integer('product_id'), $request->integer('quantity'), $request->user()?->id);

        return new EquipmentUnitResource($this->loadDetail($equipmentUnit));
    }

    /**
     * Quita un insumo de la maqueta: `outcome` devuelto (vuelve al stock) o gastado. No borra la fila.
     * POST /api/equipment-units/{equipmentUnit}/supplies/{supply}/remove
     */
    public function detachSupply(RemoveScaleModelSupplyRequest $request, EquipmentUnit $equipmentUnit, ScaleModelSupply $supply, EquipmentUnitService $units): EquipmentUnitResource
    {
        $units->detachSupply($equipmentUnit, $supply, $request->string('outcome')->toString(), $request->user()?->id);

        return new EquipmentUnitResource($this->loadDetail($equipmentUnit));
    }

    /**
     * GET /api/equipment-units/{equipmentUnit}/barcode
     */
    public function barcode(EquipmentUnit $equipmentUnit, BarcodeService $barcodeService): JsonResponse
    {
        Gate::authorize('view', $equipmentUnit);

        return response()->json([
            'equipment_unit_id' => $equipmentUnit->id,
            'product_id' => $equipmentUnit->product_id,
            'code' => $equipmentUnit->code,
            'barcode_svg' => $barcodeService->generateSvg($equipmentUnit->code),
            'barcode_image_uri' => $barcodeService->generateBarcodeImageUri($equipmentUnit->code),
            'barcode_html' => $barcodeService->generateHtml($equipmentUnit->code),
        ]);
    }

    /**
     * GET /api/equipment-units/{equipmentUnit}/technical-sheet
     */
    public function technicalSheet(Request $request, EquipmentUnit $equipmentUnit, EquipmentPdfService $pdfService): SymfonyResponse
    {
        Gate::authorize('view', $equipmentUnit);

        return $pdfService->download(
            $pdfService->unitTechnicalSheet($equipmentUnit, $request->user()),
            'hoja-de-vida-'.$equipmentUnit->code.'.pdf'
        );
    }

    /**
     * Ficha técnica de la unidad: ficha de registro de mantenimiento (formulario INACAP).
     * GET /api/equipment-units/{equipmentUnit}/maintenance-sheet
     */
    public function maintenanceSheet(EquipmentUnit $equipmentUnit, EquipmentPdfService $pdfService): SymfonyResponse
    {
        Gate::authorize('view', $equipmentUnit);

        return $pdfService->download(
            $pdfService->unitMaintenanceSheet($equipmentUnit),
            'ficha-tecnica-'.$equipmentUnit->code.'.pdf'
        );
    }

    /**
     * Etiqueta PDF 50x30 mm de la unidad para la impresora térmica.
     * GET /api/equipment-units/{equipmentUnit}/label
     */
    public function label(EquipmentUnit $equipmentUnit, BarcodeService $barcodeService, EquipmentPdfService $pdfService): SymfonyResponse
    {
        Gate::authorize('view', $equipmentUnit);

        return $pdfService->download(
            $pdfService->label($equipmentUnit->code, $barcodeService, request()->query('orientation') === 'portrait'),
            'etiqueta-'.$equipmentUnit->code.'.pdf'
        );
    }

    private function loadDetail(EquipmentUnit $unit): EquipmentUnit
    {
        return $unit->load([...self::LIST_RELATIONS, 'loanItems.loan', 'components.product', 'parentUnit.product', 'supplies.product']);
    }
}
