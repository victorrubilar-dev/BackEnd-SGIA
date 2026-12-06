<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConfirmInvoiceIntakeRequest;
use App\Http\Requests\Export\ExportInvoiceIntakesRequest;
use App\Http\Requests\StoreInvoiceIntakeRequest;
use App\Http\Resources\InvoiceIntakeResource;
use App\Models\AnnualBudget;
use App\Models\InvoiceIntake;
use App\Models\Purchase;
use App\Models\User;
use App\Reports\InvoiceIntakesReport;
use App\Reports\ReportExporter;
use App\Services\InvoiceIntakeService;
use App\Services\PurchaseRequestService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceIntakeController extends Controller
{
    /**
     * Query params: status, annual_budget_id, from, to, per_page. DIR-01 solo ve sus carreras.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', InvoiceIntake::class);

        $request->validate([
            'status' => ['sometimes', 'string', 'in:'.implode(',', InvoiceIntake::STATUSES)],
            'annual_budget_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ]);

        $query = $this->filter(InvoiceIntake::query(), $request);

        return InvoiceIntakeResource::collection($query->with(['purchase:id,code,status', 'annualBudget'])->orderByDesc('received_at')->orderByDesc('id')->paginate($this->perPage($request)));
    }

    /**
     * Reporte Excel de las facturas con los filtros del listado, más `purchase_id` y `purchase_request_code` (docs/reportes-excel.md).
     */
    public function export(ExportInvoiceIntakesRequest $request, ReportExporter $exporter): Response|JsonResponse
    {
        $query = $this->filter(InvoiceIntake::query(), $request)
            ->when($request->filled('purchase_id'), fn (Builder $q) => $q->where('purchase_id', $request->integer('purchase_id')))
            ->when($request->filled('purchase_request_code'), fn (Builder $q) => $q->whereHas(
                'purchase.purchaseRequest',
                fn (Builder $r) => $r->where('code', 'ilike', '%'.$request->string('purchase_request_code').'%'),
            ));

        return $exporter->respond(new InvoiceIntakesReport($request, $query), $request);
    }

    /**
     * Filtros del listado (`status`, `annual_budget_id`, `from`/`to` de recepción), compartidos con el reporte Excel.
     *
     * @param  Builder<InvoiceIntake>  $query
     * @return Builder<InvoiceIntake>
     */
    private function filter(Builder $query, Request $request): Builder
    {
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('annual_budget_id')) {
            $query->where('annual_budget_id', $request->integer('annual_budget_id'));
        }

        if ($request->filled('from')) {
            $query->whereDate('received_at', '>=', $request->date('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('received_at', '<=', $request->date('to'));
        }

        return $query;
    }

    public function store(StoreInvoiceIntakeRequest $request, InvoiceIntakeService $service, PurchaseRequestService $purchaseRequests): JsonResponse
    {
        $budget = $request->filled('annual_budget_id') ? AnnualBudget::findOrFail($request->integer('annual_budget_id')) : null;
        Gate::authorize('create', [InvoiceIntake::class, $budget]);

        $purchaseId = $request->filled('purchase_id') ? $request->integer('purchase_id') : null;
        $purchase = $request->filled('purchase_request_code')
            ? $purchaseRequests->orderForInvoice($request->string('purchase_request_code')->toString(), $purchaseId)
            : ($purchaseId !== null ? Purchase::findOrFail($purchaseId) : null);

        // Por código de solicitud la OC ya se validó (`con_oc`); su reserva puede estar liberada por una factura anulada.
        $intake = $service->createDraft($request->file('file'), $budget, $request->user()->id, $purchase, requireReservation: ! $request->filled('purchase_request_code'), withoutPurchase: $request->boolean('without_purchase'));

        // El pañol no ve presupuestos: solo se le confirma lo leído.
        if ($request->user()->role === User::ROLE_WAREHOUSE) {
            return response()->json(['data' => [
                'id' => $intake->id,
                'status' => $intake->status,
                'document_number' => $intake->document_number,
                'items_count' => count($intake->raw_ocr_payload['items'] ?? []),
            ]], 201);
        }

        return (new InvoiceIntakeResource($intake->load(['items', 'purchase', 'annualBudget'])))->response()->setStatusCode(201);
    }

    public function show(InvoiceIntake $invoiceIntake): InvoiceIntakeResource
    {
        $invoiceIntake->load(['items.product.cajon.location', 'purchase', 'annualBudget']);
        Gate::authorize('view', $invoiceIntake);

        return new InvoiceIntakeResource($invoiceIntake);
    }

    public function file(InvoiceIntake $invoiceIntake): StreamedResponse
    {
        Gate::authorize('view', $invoiceIntake);

        abort_unless(
            $invoiceIntake->pdf_path && Storage::disk('local')->exists($invoiceIntake->pdf_path),
            404,
            'El ingreso no tiene archivo.'
        );

        return Storage::disk('local')->download($invoiceIntake->pdf_path);
    }

    public function confirm(ConfirmInvoiceIntakeRequest $request, InvoiceIntake $invoiceIntake, InvoiceIntakeService $service, PurchaseRequestService $purchaseRequests): InvoiceIntakeResource
    {
        if ($request->boolean('historical')) {
            $intake = $service->confirmHistorical(
                $invoiceIntake,
                $request->validated('document_number'),
                $request->validated('items'),
                $request->user()->id,
                $request->validated('historical_reason'),
                $request->validated('career_id'),
            );

            return new InvoiceIntakeResource($intake->load(['items.product.cajon.location', 'annualBudget']));
        }

        $purchaseId = $request->validated('purchase_id');

        if ($request->filled('purchase_request_code')) {
            $purchaseId = $purchaseRequests->orderForInvoice($request->string('purchase_request_code')->toString(), $purchaseId)->id;
        }

        $intake = $service->confirm(
            $invoiceIntake,
            $request->validated('document_number'),
            $request->validated('items'),
            $request->user()->id,
            $purchaseId,
            $request->validated('annual_budget_id'),
            $request->boolean('allow_over_budget'),
            $request->user()->role === User::ROLE_DIRECTOR,
            $request->has('without_purchase') ? $request->boolean('without_purchase') : null,
        );

        return new InvoiceIntakeResource($intake->load(['items.product.cajon.location', 'purchase', 'annualBudget']));
    }

    public function cancel(Request $request, InvoiceIntake $invoiceIntake, InvoiceIntakeService $service): InvoiceIntakeResource
    {
        Gate::authorize('update', $invoiceIntake);

        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason'];

        return new InvoiceIntakeResource($service->cancel($invoiceIntake, $request->user()->id, trim($reason)));
    }
}
