<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Database\Seeders\DefensaDemoSeeder;
use App\Models\Product;
use App\Models\MaintenanceRecord;
use App\Models\MaintenanceDocument;
use App\Models\EquipmentUnit;
use App\Models\AnnualBudget;
use App\Models\FailedLogin;
use App\Models\IncidentReport;
use App\Models\InvoiceIntake;
use App\Models\Loan;
use App\Models\LoginRecord;
use App\Models\PurchaseRequest;
use App\Models\Student;
use App\Models\User;
use App\Rules\ChileanRut;
use App\Services\PurchaseRequestStateMachine;
use Database\Seeders\DemoCasesSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Los datos de presentación deben poder leerse por la API (antes `/novedades` daba 500 por `problems` mal formados).
 */
class DemoCasesSeederTest extends TestCase
{
    use DatabaseTransactions;

    public function test_seeded_incident_reports_are_listed(): void
    {
        Notification::fake();
        Storage::fake('local');
        $this->seed(DemoCasesSeeder::class);

        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_DIRECTOR, 'is_active' => true]));

        $this->getJson('/api/incident-reports?per_page=100')
            ->assertOk()
            ->assertJsonStructure(['data' => [['problems' => [['type', 'description', 'label']]]]]);
    }

    /** Sin las imágenes de pruebas-facturas/ el seeder funciona igual y deja datos de cada etapa para la presentación. */
    public function test_seeds_variety_for_every_module(): void
    {
        Notification::fake();
        Storage::fake('local');
        $this->seed(DemoCasesSeeder::class);

        // Todas las etapas de la solicitud de compra, incluida una facturada.
        $this->assertEqualsCanonicalizing(
            PurchaseRequestStateMachine::STATUSES,
            PurchaseRequest::distinct()->pluck('status')->all()
        );
        // Préstamos en cola, en proceso y atrasados; la cuenta de presentación tiene los suyos.
        $this->assertGreaterThanOrEqual(5, Loan::where('status', Loan::STATUS_PENDING)->where('type', Loan::TYPE_REMOTE)->count());
        $this->assertSame(0, Loan::where('type', Loan::TYPE_DIRECT)->whereNot('status', Loan::STATUS_PROCESSED)->count());
        $this->assertGreaterThanOrEqual(3, Loan::where('status', Loan::STATUS_PROCESSED)->whereNull('returned_at')->where('due_date', '<', today())->count());
        $this->assertGreaterThanOrEqual(4, Loan::whereHas('requester', fn ($q) => $q->where('email', 'docente@sgia.cl'))->count());
        $this->assertGreaterThanOrEqual(4, IncidentReport::whereHas('reporter', fn ($q) => $q->where('email', 'docente@sgia.cl'))->count());
        // Estudiantes con RUT válido y algunos inactivos; un docente inactivo; accesos para Monitoreo.
        $this->assertTrue(Student::all()->every(fn (Student $s) => ChileanRut::isValid($s->rut)));
        $this->assertGreaterThan(0, Student::where('is_active', false)->count());
        $this->assertSame(1, User::withRole(User::ROLE_TEACHER)->where('is_active', false)->count());
        $this->assertGreaterThan(0, LoginRecord::count());
        $this->assertGreaterThan(0, FailedLogin::where('reason', FailedLogin::REASON_THROTTLED)->count());
        // Cada factura sembrada tiene su archivo (PDF de demostración si falta la imagen original).
        foreach (InvoiceIntake::pluck('pdf_path') as $path) {
            Storage::disk('local')->assertExists($path);
        }
    }

    /** Un caso por cada valor de los campos de inventario, préstamos, novedades, mantenciones y compras. */
    public function test_seeds_one_case_per_field_value(): void
    {
        Notification::fake();
        Storage::fake('local');
        $this->seed(DemoCasesSeeder::class);
        $values = fn (string $table, string $column) => DB::table($table)->whereNotNull($column)->distinct()->pluck($column)->all();

        // Inventario.
        $this->assertEqualsCanonicalizing(Product::TYPES, $values('products', 'type'));
        $this->assertEqualsCanonicalizing(Product::MAINTENANCE_PRIORITIES, $values('products', 'maintenance_priority'));
        $this->assertEqualsCanonicalizing(EquipmentUnit::STATUSES, $values('equipment_units', 'status'));
        $this->assertTrue(Product::where('type', Product::TYPE_EQUIPMENT)->where('is_active', false)->exists());
        $this->assertTrue(Product::whereNull('career_id')->exists());
        $this->assertTrue(Product::whereNotNull('photo_path')->exists());
        $this->assertTrue(EquipmentUnit::where('codigo_activo', 'AF-2024-0077-02')->exists());
        $this->assertTrue(EquipmentUnit::whereNull('serial_number')->exists());
        // El equipo y sus unidades comparten el número.
        foreach (Product::whereHas('units')->get() as $product) {
            $this->assertSame($product->barcode, $product->unit_code_base, $product->name);
        }

        // Préstamos y devoluciones.
        $this->assertEqualsCanonicalizing(Loan::STATUSES, $values('loans', 'status'));
        $this->assertEqualsCanonicalizing(['bueno', 'regular', 'danado', 'extraviado'], $values('loan_item_units', 'return_condition'));
        $partial = Loan::whereNull('returned_at')->whereHas('items.units', fn ($q) => $q->whereNotNull('loan_item_units.returned_at'))->exists();
        $this->assertTrue($partial, 'Falta una devolución parcial.');
        $this->assertTrue(EquipmentUnit::where('status', EquipmentUnit::STATUS_ON_LOAN)->whereHas('openIncidentReport')->exists());
        $this->assertTrue(Loan::whereNotNull('student_id')->whereNull('returned_at')->exists());

        // Novedades: todos los estados, del formulario y anteriores, a nombre de un alumno y con firma, foto y adjunto.
        $this->assertEqualsCanonicalizing(IncidentReport::STATUSES, $values('incident_reports', 'status'));
        $this->assertTrue(IncidentReport::whereNull('problems')->exists());
        $this->assertTrue(IncidentReport::whereNotNull('signature_path')->whereNotNull('evidence_photo_path')->whereNotNull('attachment')->exists());
        $this->assertTrue(IncidentReport::whereIn('teacher_name', Student::pluck('full_name'))->exists(), 'Falta un informe a nombre de un alumno.');

        // Mantenciones y documentos.
        $this->assertEqualsCanonicalizing(MaintenanceRecord::STATUSES, $values('maintenance_records', 'status'));
        $this->assertEqualsCanonicalizing(MaintenanceRecord::TYPES, $values('maintenance_records', 'maintenance_type'));
        $this->assertEqualsCanonicalizing(MaintenanceRecord::MODES, $values('maintenance_records', 'execution_mode'));
        $this->assertEqualsCanonicalizing(MaintenanceRecord::RESULTS, $values('maintenance_records', 'result'));
        $this->assertTrue(MaintenanceRecord::where('status', MaintenanceRecord::STATUS_IN_PROGRESS)->whereNotNull('incident_report_id')->exists());
        $this->assertTrue(MaintenanceRecord::where('rev_c_approved', true)->where('applies_recf', true)->whereNotNull('purchase_order_number')->exists());
        $this->assertEqualsCanonicalizing(MaintenanceDocument::TYPES, $values('maintenance_documents', 'document_type'));
        $this->assertTrue(MaintenanceDocument::where('valid_until', '<', today())->exists());

        // Compras: facturas en cada estado, directa e histórica; solicitudes en cada etapa; la demo de la defensa.
        $this->assertEqualsCanonicalizing(InvoiceIntake::STATUSES, $values('invoice_intakes', 'status'));
        $this->assertTrue(InvoiceIntake::where('without_purchase', true)->where('status', InvoiceIntake::STATUS_CONFIRMED)->exists());
        $this->assertTrue(InvoiceIntake::where('is_historical', true)->exists());
        $this->assertTrue(AnnualBudget::where('year', 2025)->exists());
        $this->assertSame(count(DefensaDemoSeeder::PRODUCTS), Product::whereIn('name', array_keys(DefensaDemoSeeder::PRODUCTS))->count());
    }
}
