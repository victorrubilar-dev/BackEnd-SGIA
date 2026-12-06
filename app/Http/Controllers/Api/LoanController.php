<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\InvalidLoanStatusTransition;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApproveLoanRequest;
use App\Http\Requests\DeliverLoanRequest;
use App\Http\Requests\RejectLoanRequest;
use App\Http\Requests\StoreLoanCheckinRequest;
use App\Http\Requests\StoreLoanCheckoutRequest;
use App\Http\Requests\StoreLoanRequest;
use App\Http\Resources\LoanResource;
use App\Http\Resources\LoanReviewResource;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\User;
use App\Reports\LoansReport;
use App\Reports\ReportExporter;
use App\Services\EquipmentPdfService;
use App\Services\LoanService;
use App\Services\LoanStateMachine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class LoanController extends Controller
{
    /**
     * Registra una solicitud remota de préstamo del docente (REQ-09).
     *
     * Body: items (product_id + quantity), career_id, subject, loan_date, start_time, end_time,
     * storeroom_id y location_id (o, en clientes antiguos, room y time_block).
     * La solicitud nace en estado `pendiente` hasta que el pañol la procese.
     */
    public function store(StoreLoanRequest $request, LoanService $loanService): JsonResponse
    {
        $loan = $loanService->createRequest($request->validated(), $request->user());

        $data = (new LoanResource($loan->load(['items.product', 'career', 'storeroom', 'location', 'requester'])))->resolve();

        return response()->json([
            'message' => 'Solicitud enviada correctamente.',
            'loan' => $data,
            'data' => $data,
        ], 201);
    }

    /**
     * Lista las solicitudes propias del docente autenticado (REQ-09).
     *
     * Query params: estado (alias: status), storeroom_id, career_id, loan_date, per_page.
     */
    public function myRequests(Request $request): AnonymousResourceCollection
    {
        $query = Loan::where('requested_by', $request->user()->id)
            ->with(['items.product', 'items.units.cajon.location', 'career', 'storeroom', 'location', 'requester'])
            ->orderByDesc('created_at');

        foreach (['storeroom_id', 'career_id'] as $column) {
            if ($request->filled($column)) {
                $query->where($column, $request->integer($column));
            }
        }

        if ($request->filled('loan_date')) {
            $query->whereDate('loan_date', $request->date('loan_date'));
        }

        $status = $request->input('estado', $request->input('status'));

        if ($status !== null && ! LoanStateMachine::isValidStatus((string) $status)) {
            throw ValidationException::withMessages([
                'estado' => 'El estado debe ser: pendiente, en_proceso, procesado o rechazado.',
            ]);
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        $perPage = $this->perPage($request);

        return LoanResource::collection($query->paginate($perPage));
    }

    /**
     * Historial de préstamos con filtros (REQ-11).
     *
     * Query params: estado (alias status), insumo (alias product / product_id),
     * profesor (alias teacher / borrower), sala (alias room), tipo (alias type),
     * search (código o asignatura), per_page.
     *
     * Cada préstamo incluye el campo explícito `status` más los booleanos
     * `is_processed` / `is_in_progress` para que el cliente diferencie
     * visualmente los préstamos procesados de los que siguen en proceso.
     */
    public function index(Request $request, LoanService $loanService): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Loan::class);

        $query = Loan::visibleTo($request->user())
            ->with(['items.product.location', 'items.product.cajon', 'items.units.cajon.location', 'items.units.openIncidentReport', 'requester', 'student', 'career', 'storeroom', 'location'])
            ->orderByDesc('created_at');

        $loanService->applyHistoryFilters($query, $request);

        $perPage = $this->perPage($request);

        return LoanResource::collection($query->paginate($perPage));
    }

    /**
     * Detalle de un préstamo: ítems con stock y ubicación, personas
     * involucradas y transiciones permitidas (REQ-11).
     */
    public function show(Loan $loan): LoanResource
    {
        Gate::authorize('view', $loan);

        return new LoanResource(
            $loan->load(['items.product.location', 'items.product.cajon', 'items.units.cajon.location', 'items.units.openIncidentReport', 'requester', 'approver', 'processor', 'student', 'career', 'storeroom', 'location'])
        );
    }

    /**
     * Solicitudes remotas pendientes de despachar en el pañol (REQ-10).
     *
     * Cada ítem incluye la cantidad solicitada, el stock disponible y la
     * ubicación física (sala / cajón) del producto.
     */
    public function pending(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('pending', Loan::class);

        $query = Loan::where('status', LoanStateMachine::STATUS_PENDING)
            ->where('type', Loan::TYPE_REMOTE)
            ->with(['items.product.location', 'items.units.cajon.location', 'requester', 'career', 'storeroom', 'location'])
            ->orderBy('created_at');

        // La cola de cada pañolero es la de su pañol; el administrador ve todas (y puede filtrar).
        $query->visibleTo($request->user());
        if (! $request->user()->hasRole(User::ROLE_WAREHOUSE) && $request->filled('storeroom_id')) {
            $query->where('storeroom_id', $request->integer('storeroom_id'));
        }

        $perPage = $this->perPage($request);

        return LoanResource::collection($query->paginate($perPage));
    }

    /**
     * Revisión previa a la aprobación: unidades propuestas y disponibles con su ubicación (REQ-10).
     */
    public function review(Loan $loan, LoanService $loanService): LoanReviewResource|JsonResponse
    {
        Gate::authorize('approve', $loan);

        try {
            return new LoanReviewResource($loanService->review($loan));
        } catch (InvalidLoanStatusTransition $e) {
            return $this->invalidTransitionResponse($e, $loan);
        }
    }

    /**
     * Aprueba la solicitud: descuenta el stock, asigna las unidades elegidas en la revisión o,
     * si no vienen, automáticas, y notifica al docente (REQ-10).
     */
    public function approve(ApproveLoanRequest $request, Loan $loan, LoanService $loanService): JsonResponse
    {
        try {
            $loanService->approve($loan, $request->user(), $request->validated('items', []));
        } catch (InvalidLoanStatusTransition $e) {
            return $this->invalidTransitionResponse($e, $loan);
        }

        return response()->json([
            'message' => "Préstamo {$loan->code} aprobado: stock descontado y docente notificado.",
            'allowed_transitions' => LoanStateMachine::allowedFrom($loan->status),
            'loan' => new LoanResource($loan->fresh(['items.product', 'items.units.cajon.location', 'career'])),
        ]);
    }

    /**
     * Rechaza la solicitud indicando el motivo y notifica al docente (REQ-10).
     */
    public function reject(RejectLoanRequest $request, Loan $loan, LoanService $loanService): JsonResponse
    {
        try {
            $loanService->reject($loan, $request->user(), $request->validated('rejection_reason'));
        } catch (InvalidLoanStatusTransition $e) {
            return $this->invalidTransitionResponse($e, $loan);
        }

        return response()->json([
            'message' => "Préstamo {$loan->code} rechazado: el docente fue notificado con el motivo.",
            'allowed_transitions' => LoanStateMachine::allowedFrom($loan->status),
            'loan' => new LoanResource($loan->load('career')),
        ]);
    }

    /**
     * Confirma la entrega material al docente: `en_proceso` -> `procesado`
     * y notifica al solicitante (REQ-10).
     */
    public function deliver(DeliverLoanRequest $request, Loan $loan, LoanService $loanService): JsonResponse
    {
        try {
            $loanService->deliver($loan, $request->user(), $request->validated('items', []));
        } catch (InvalidLoanStatusTransition $e) {
            return $this->invalidTransitionResponse($e, $loan);
        }

        return response()->json([
            'message' => "Préstamo {$loan->code} entregado y marcado como procesado.",
            'allowed_transitions' => LoanStateMachine::allowedFrom($loan->status),
            'loan' => new LoanResource($loan->load(['items.units.cajon.location', 'career'])),
        ]);
    }

    /**
     * Registra un préstamo presencial directo (profesor/estudiante, insumo,
     * cantidad, asignatura, sala y fecha): descuenta stock y nace `procesado`
     * (REQ-10).
     */
    public function storeCheckout(StoreLoanCheckoutRequest $request, LoanService $loanService): JsonResponse
    {
        $loan = $loanService->checkout($request->validated(), $request->user());

        $data = (new LoanResource($loan->load(['items.product', 'items.units.cajon.location', 'student', 'career', 'storeroom', 'location'])))->resolve();

        return response()->json([
            'message' => 'Préstamo presencial registrado y stock descontado.',
            'loan' => $data,
            'data' => $data,
        ], 201);
    }

    /**
     * Response for transitions that violate the state machine.
     *
     * @return JsonResponse<int, array<string, mixed>>
     */
    private function invalidTransitionResponse(
        InvalidLoanStatusTransition $e,
        Loan $loan
    ): JsonResponse {
        return $this->unprocessable($e->getMessage(), 'status', [
            'current_status' => $loan->status,
            'attempted_status' => $e->to,
            'allowed_transitions' => LoanStateMachine::allowedFrom($loan->status),
        ]);
    }

    /**
     * Registra la devolución de ítems de un préstamo entregado (REQ-10).
     *
     * POST /api/loans/checkin
     */
    public function checkin(StoreLoanCheckinRequest $request, LoanService $loanService): JsonResponse
    {
        Gate::authorize('checkinLoan', Loan::findOrFail($request->validated('loan_id')));

        $loan = $loanService->checkin($request->validated(), $request->user());

        $message = $loan->returned_at !== null
            ? "Préstamo {$loan->code} devuelto por completo."
            : "Devolución parcial registrada en el préstamo {$loan->code}.";

        return response()->json([
            'message' => $message,
            'data' => (new LoanResource($loan))->resolve(),
        ]);
    }

    /**
     * El docente cancela una solicitud propia que sigue pendiente (REQ-09).
     *
     * DELETE /api/loans/requests/{loan}
     */
    public function cancel(Loan $loan, LoanService $loanService): Response
    {
        Gate::authorize('cancel', $loan);

        $loanService->cancelRequest($loan);

        return response()->noContent();
    }

    /**
     * Exporta el historial de préstamos en CSV (abre en Excel) o PDF.
     *
     * GET /api/loans/export?format=csv|excel|xlsx|pdf&from=YYYY-MM-DD&to=YYYY-MM-DD (`excel` y `xlsx`: .xlsx real)
     * más los mismos filtros de GET /api/loans.
     */
    public function export(Request $request, LoanService $loanService, EquipmentPdfService $pdfService, ReportExporter $exporter): SymfonyResponse
    {
        Gate::authorize('viewAny', Loan::class);

        $validated = $request->validate([
            'format' => ['nullable', 'in:csv,pdf,excel,xlsx'],
            'preview' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $query = Loan::visibleTo($request->user())->orderBy('loan_date')->orderBy('id');
        $loanService->applyHistoryFilters($query, $request);

        if (! empty($validated['from'])) {
            $query->whereDate('loan_date', '>=', $validated['from']);
        }

        if (! empty($validated['to'])) {
            $query->whereDate('loan_date', '<=', $validated['to']);
        }

        // Excel real (.xlsx) con hojas «Préstamos», «Detalle» e «Info» (docs/reportes-excel.md); tope de ReportExporter.
        // La vista previa (`preview=1`, docs/centro-reportes.md) es siempre la del Excel.
        if ($request->boolean('preview') || in_array($validated['format'] ?? 'csv', ['excel', 'xlsx'], true)) {
            return $exporter->respond(new LoansReport($request, $query), $request);
        }

        // Tope de seguridad: un export no debe cargar la tabla completa en memoria.
        $loans = $query->with(['items.units', 'requester', 'career'])->limit(5000)->get();
        $stamp = now()->format('Ymd-His');

        if (($validated['format'] ?? 'csv') === 'pdf') {
            return $pdfService->download(
                $pdfService->loansReport($loans, $validated['from'] ?? null, $validated['to'] ?? null),
                "prestamos-{$stamp}.pdf"
            );
        }

        $headers = ['Código', 'Tipo', 'Estado', 'Solicitante', 'Asignatura', 'Carrera', 'Sala', 'Fecha', 'Vencimiento', 'Devuelto', 'Atrasado', 'Ítems'];
        $rows = $loans->map(fn (Loan $loan): array => $this->exportRow($loan))->all();

        return response()->streamDownload(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM para que Excel lea UTF-8
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, "prestamos-{$stamp}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Fila del historial para CSV y Excel (mismas columnas en ambos).
     *
     * @return list<string|null>
     */
    private function exportRow(Loan $loan): array
    {
        return [
            $loan->code,
            $loan->type,
            $loan->status,
            $loan->borrower_name ?? $loan->requester?->name,
            $loan->subject,
            $loan->career?->name,
            $loan->room,
            $loan->loan_date?->toDateString(),
            ($loan->due_date ?? $loan->loan_date)?->toDateString(),
            $loan->returned_at?->toDateTimeString(),
            $loan->isOverdue() ? 'sí' : 'no',
            $loan->items->map(fn (LoanItem $i) => "{$i->name} x{$i->quantity}".($i->units->isNotEmpty() ? ' ['.$i->units->pluck('code')->implode(', ').']' : ''))->implode('; '),
        ];
    }
}
