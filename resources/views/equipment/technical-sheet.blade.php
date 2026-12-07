{{--
    Ficha técnica del equipo = «Ficha de registro de mantenimiento de equipo» de INACAP («CALIBRADOR DE PRESION 3.docx»).
    Copia el formulario institucional, no el estilo Trazo del resto de los PDFs. Una hoja por unidad física (serie y
    código de inventario propios); un producto sin unidades sale en una sola hoja sin serie.
--}}
@php
    use App\Models\MaintenanceRecord;

    $date = fn ($at) => $at?->locale('es')->translatedFormat('d/F/Y');
    $checks = fn ($r) => collect(['REV-A' => $r->rev_a_approved, 'REV-B' => $r->rev_b_approved, 'REV-C' => $r->rev_c_approved, 'PRFG' => $r->pfg_approved])->filter()->keys()->implode(' , ');
    $period = $product->requires_calibration && $product->maintenance_frequency_months
        ? $product->maintenance_frequency_months.' '.($product->maintenance_frequency_months == 1 ? 'mes' : 'meses')
        : '';
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Ficha técnica · {{ $product->name }}</title>
    <style>
        @page { margin: 14mm 15mm 16mm 15mm; }
        body { margin: 0; font-family: 'DejaVu Sans', sans-serif; font-size: 8pt; color: #000; }
        .sheet + .sheet { page-break-before: always; }
        .logo { height: 34pt; margin-bottom: 10pt; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 8pt; }
        td, th { border: 0.75pt solid #000; padding: 4pt 5pt; vertical-align: middle; }
        th { font-weight: bold; text-align: center; font-size: 7.5pt; }
        .title { background: #A6A6A6; text-align: center; font-weight: bold; font-size: 10pt; padding: 6pt; }
        .k { font-weight: bold; width: 26%; background: #D9D9D9; }
        .k2 { font-weight: bold; width: 17%; background: #D9D9D9; }
        .v2 { width: 33%; }
        .band { background: #BFBFBF; height: 8pt; padding: 0; }
        .log td { height: 18pt; text-align: center; font-weight: bold; }
        .u { text-decoration: underline; }
        .activity { display: block; margin-top: 2pt; font-weight: normal; font-size: 7.5pt; }
        .sign { margin-top: 48pt; text-align: center; }
    </style>
</head>
<body>
@foreach ($units as $unit)
    @php
        $location = $unit?->cajon?->location ?? $product->cajon?->location ?? $product->location;
        $records = $unit ? $unit->maintenanceRecords->where('status', MaintenanceRecord::STATUS_FINISHED) : collect();
        $pending = $unit?->maintenanceRecords->where('status', MaintenanceRecord::STATUS_IN_PROGRESS)->sortByDesc('started_at')->first();
        $blankRows = max(1, 8 - $records->count());
    @endphp
    <div class="sheet">
        @if ($logo)<img class="logo" src="{{ $logo }}" alt="INACAP">@endif

        <table><tr><td class="title">FICHA DE REGISTRO DE MANTENIMIENTO DE EQUIPO</td></tr></table>

        <table>
            <tr><td class="k">NOMBRE DEL EQUIPO</td><td>{{ $product->name }}</td></tr>
            <tr><td class="k">TIPO DE EQUIPO</td><td>{{ $product->category?->name }}</td></tr>
            <tr><td class="k">AREA</td><td>{{ $product->area }}</td></tr>
            <tr><td class="k">FECHA SOLICITUD MANTENIMIENTO</td><td>{{ $date($pending?->started_at) }}</td></tr>
        </table>

        <table>
            {{-- shortcut: el sistema no guarda código de proyecto; queda en blanco para llenar a mano. --}}
            <tr><td class="k2">MARCA</td><td class="v2">{{ $product->brand }}</td><td class="k2">MODELO</td><td class="v2">{{ $product->model }}</td></tr>
            <tr><td class="k2">UBICACIÓN</td><td class="v2">{{ $location?->storeroom?->name ?? $location?->nombre }}</td><td class="k2">SERIE</td><td class="v2">{{ $unit?->serial_number }}</td></tr>
        </table>

        <table>
            <tr><td class="k2">CODIGO INVENTARIO</td><td class="v2">{{ $unit ? ($unit->codigo_activo ?? $unit->code) : ($product->codigo_activo ?? $product->barcode) }}</td><td class="k2">CODIGO PROYECTO</td><td class="v2"></td></tr>
            <tr><td class="k2">PERIODO CALIBRACIÓN</td><td colspan="3">{{ $period }}</td></tr>
        </table>

        <table class="log">
            <tr><td colspan="6" class="band"></td></tr>
            <tr>
                <th colspan="2">FECHA DE REALIZACIÓN (DIA/MES/AÑO)</th>
                <th rowspan="2" style="width: 30%">DESCRIPCION DE LA ACTIVIDAD</th>
                <th rowspan="2" style="width: 15%">NOMBRE EMPRESA</th>
                <th rowspan="2" style="width: 11%">ORDEN DE COMPRA</th>
                <th rowspan="2" style="width: 11%">COSTO</th>
            </tr>
            <tr>
                <th style="width: 16.5%">MANTENIMIENTO PREVENTIVO</th>
                <th style="width: 16.5%">MANTENIMIENTO CORRECTIVO</th>
            </tr>
            @foreach ($records as $record)
                @php($corrective = $record->maintenance_type === MaintenanceRecord::TYPE_CORRECTIVE)
                <tr>
                    <td>{{ $corrective ? '' : $date($record->finished_at) }}</td>
                    <td>{{ $corrective ? $date($record->finished_at) : '' }}</td>
                    {{-- Checklist aprobado como en el formulario y debajo la actividad realizada (los registros antiguos solo traen notas técnicas). --}}
                    @php($activity = $record->activity_description ?? $record->technical_notes)
                    <td>{{ $checks($record) }}@if ($activity)<span class="activity">{{ $activity }}</span>@endif</td>
                    <td><span class="u">{{ $record->externalSupplier?->name ?? 'Interno' }}</span></td>
                    <td>{{ $record->purchase_order_number }}</td>
                    <td>{{ (float) $record->repair_cost > 0 ? '$'.number_format((float) $record->repair_cost, 0, ',', '.') : '' }}</td>
                </tr>
            @endforeach
            @for ($i = 0; $i < $blankRows; $i++)
                <tr><td></td><td></td><td></td><td></td><td></td><td></td></tr>
            @endfor
        </table>

        <div class="sign">
            ___________________________<br>
            Nombre – Firma Colaborador
        </div>
    </div>
@endforeach
</body>
</html>
