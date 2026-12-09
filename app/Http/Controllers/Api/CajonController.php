<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\BulkDeleteCajonRequest;
use App\Http\Requests\StoreCajonRequest;
use App\Http\Requests\UpdateCajonRequest;
use App\Http\Resources\CajonResource;
use App\Models\Cajon;
use App\Models\Estante;
use App\Services\BarcodeService;
use App\Services\EquipmentPdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class CajonController extends Controller
{
    /**
     * Display a listing of cajones.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Cajon::with(['location', 'estante', 'creator', 'updater'])->withCount('products')->visibleTo($request->user());

        if ($request->filled('location_id')) {
            $query->where('location_id', $request->integer('location_id'));
        }

        // REQ-22: cajones de un estante o sin estante (para asignarlos desde el mapa).
        if ($request->filled('estante_id')) {
            $query->where('estante_id', $request->integer('estante_id'));
        }

        if ($request->boolean('sin_estante')) {
            $query->whereNull('estante_id');
        }

        if ($request->filled('search')) {
            $search = '%'.$request->string('search').'%';
            $query->where(function ($q) use ($search) {
                $q->where('codigo', 'ilike', $search)
                    ->orWhere('descripcion', 'ilike', $search)
                    ->orWhereHas('location', fn ($lq) => $lq->where('nombre', 'ilike', $search));
            });
        }

        $perPage = $this->perPage($request);
        $cajones = $query->orderBy('codigo')->paginate($perPage);

        return CajonResource::collection($cajones);
    }

    /**
     * Store a newly created cajon in storage.
     */
    public function store(StoreCajonRequest $request): JsonResponse
    {
        $validated = $request->validated();
        // shortcut: dos altas automáticas simultáneas en la misma sala chocan en el índice único de `barcode` (500); bastaría reintentar si pasa.
        $validated['codigo'] ??= Cajon::nextCode(
            $validated['location_id'],
            isset($validated['estante_id']) ? Estante::find($validated['estante_id']) : null,
        );
        $validated['created_by'] = $request->user()?->id;
        $validated['updated_by'] = $request->user()?->id;

        $cajon = Cajon::create($validated);

        return (new CajonResource($cajon->load(['location', 'estante'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Búsqueda exacta por código escaneado (`L206-RACK-R1`), sin distinguir mayúsculas.
     */
    public function byCode(string $code): CajonResource|JsonResponse
    {
        $cajon = Cajon::with('location')->where('barcode', mb_strtoupper(trim($code)))->visibleTo(request()->user())->first();

        if ($cajon === null) {
            return response()->json(['message' => "No existe un cajón con el código {$code}."], 404);
        }

        return new CajonResource($cajon);
    }

    /**
     * Etiqueta 50x30 mm del cajón (código de barras + código), igual que la de unidades.
     */
    public function label(Cajon $cajon, BarcodeService $barcodeService, EquipmentPdfService $pdfService): SymfonyResponse
    {
        return $pdfService->download(
            $pdfService->label($cajon->barcode, $barcodeService, request()->query('orientation') === 'portrait'),
            'etiqueta-'.$cajon->barcode.'.pdf'
        );
    }

    /**
     * Display the specified cajon.
     */
    public function show(Cajon $cajon): CajonResource
    {
        return new CajonResource($cajon->load(['location', 'estante', 'creator', 'updater'])->loadCount('products'));
    }

    /**
     * Update the specified cajon in storage.
     */
    public function update(UpdateCajonRequest $request, Cajon $cajon): CajonResource
    {
        $validated = $request->validated();
        $validated['updated_by'] = $request->user()?->id;

        $cajon->update($validated);

        return new CajonResource($cajon->load(['location', 'estante', 'creator', 'updater'])->loadCount('products'));
    }

    /**
     * Remove the specified cajon from storage.
     */
    public function destroy(Request $request, Cajon $cajon): Response|JsonResponse
    {
        if (! $request->user()?->hasRole('DIR-01')) {
            return response()->json(['message' => 'No tienes permisos para eliminar cajones.'], 403);
        }

        $products = $cajon->products()->count();
        if ($products > 0) {
            return $this->unprocessable(
                "No es posible eliminar el cajón \"{$cajon->codigo}\" porque tiene {$products} producto(s) asignado(s). Reubícalos primero.",
                'cajon', ['products_count' => $products]
            );
        }

        $units = $cajon->equipmentUnits()->count();
        if ($units > 0) {
            return $this->unprocessable(
                "No es posible eliminar el cajón \"{$cajon->codigo}\" porque tiene {$units} equipo(s) asignado(s). Reubícalos primero.",
                'cajon', ['units_count' => $units]
            );
        }

        $cajon->delete();

        return response()->noContent();
    }

    /**
     * Borrado masivo. Los cajones con productos no se borran: sin `partial`
     * se rechaza todo (422); con `partial: true` se borran los libres y se
     * informan los bloqueados.
     */
    public function bulkDestroy(BulkDeleteCajonRequest $request): JsonResponse
    {
        $ids = array_values(array_unique($request->validated('ids')));

        $blocked = Cajon::whereIn('id', $ids)->withCount(['products', 'equipmentUnits'])
            ->where(fn ($q) => $q->has('products')->orHas('equipmentUnits'))->get();
        $blockedIds = $blocked->pluck('id')->all();
        $deletableIds = array_values(array_diff($ids, $blockedIds));
        $detail = $blocked->map(fn (Cajon $c) => ['id' => $c->id, 'codigo' => $c->codigo, 'products_count' => $c->products_count, 'units_count' => $c->equipment_units_count]);

        if ($blockedIds !== [] && ! $request->boolean('partial')) {
            return $this->unprocessable(
                'No es posible eliminar los cajones seleccionados porque algunos tienen productos asignados ('.$blocked->pluck('codigo')->join(', ').').',
                'ids', ['blocked_ids' => $blockedIds, 'blocked_cajones' => $detail, 'deletable_ids' => $deletableIds]
            );
        }

        if ($deletableIds === []) {
            return $this->unprocessable(
                'No se eliminó ningún cajón: todos los seleccionados tienen productos asignados.',
                'ids', ['blocked_ids' => $blockedIds, 'blocked_cajones' => $detail, 'deleted_count' => 0]
            );
        }

        $deleted = Cajon::whereIn('id', $deletableIds)->delete();

        return response()->json([
            'message' => "{$deleted} cajón(es) eliminado(s).",
            'deleted_ids' => $deletableIds,
            'deleted_count' => $deleted,
            'partial' => $blockedIds !== [],
            'blocked_ids' => $blockedIds,
            'blocked_cajones' => $detail,
        ]);
    }
}
