<?php

namespace Tests\Feature;

use App\Models\AnnualBudget;
use App\Models\Cajon;
use App\Models\EquipmentUnit;
use App\Models\FailedLogin;
use App\Models\IncidentReport;
use App\Models\InvoiceIntake;
use App\Models\Loan;
use App\Models\Location;
use App\Models\LoginRecord;
use App\Models\MaintenanceDocument;
use App\Models\MaintenanceRecord;
use App\Models\Product;
use App\Models\PurchaseRequest;
use App\Models\ScaleModelSupply;
use App\Models\Storeroom;
use App\Models\Student;
use App\Models\User;
use App\Rules\ChileanRut;
use App\Services\EquipmentUnitService;
use App\Services\PurchaseRequestStateMachine;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * El único seeder de demostración: la Sede Temuco completa, un caso por cada valor de campo y la defensa.
 *
 * Corre en un esquema propio de PostgreSQL, migrado para el test y borrado al final, sin transacción: dentro de una
 * transacción los miles de `DB::transaction` del seeder se vuelven savepoints y PostgreSQL se pone muy lento; y así
 * tampoco choca con otros tests que usen la BD de tests al mismo tiempo.
 */
class DemoSeederTest extends TestCase
{
    private string $schema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->schema = 'demo_seeder_'.getmypid();
        DB::statement("create schema {$this->schema}");
        $this->useSchema($this->schema);
        $this->artisan('migrate', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        $this->useSchema('public');
        DB::statement("drop schema if exists {$this->schema} cascade");

        parent::tearDown();
    }

    private function useSchema(string $schema): void
    {
        config(['database.connections.'.config('database.default').'.search_path' => $schema]);
        DB::purge(config('database.default'));
    }

    public function test_seeds_the_whole_campus_with_one_case_per_field_value(): void
    {
        Notification::fake();
        Storage::fake('local');
        $this->seed(DemoSeeder::class);
        $values = fn (string $table, string $column) => DB::table($table)->whereNotNull($column)->distinct()->pluck($column)->all();

        // Sede: 129 ubicaciones reales con plano, un pañol por área con pañolero, director y carreras.
        $this->assertSame(129, Location::whereNotNull('code')->count());
        $this->assertSame(3, Storeroom::count());
        foreach (['panol.automatizacion@sgia.cl', 'panol.diseno@sgia.cl', 'director.automatizacion@sgia.cl', 'director.diseno@sgia.cl'] as $email) {
            $this->assertTrue(User::where('email', $email)->exists(), $email);
        }
        $this->assertFalse(Location::whereNotNull('storeroom_id')->whereDoesntHave('estantes')->exists(), 'Hay un laboratorio sin plano.');

        // Inventario: tipos, prioridades y estados; marca y modelo salvo en maquetas; código de activo por unidad.
        $this->assertEqualsCanonicalizing(Product::TYPES, $values('products', 'type'));
        $this->assertEqualsCanonicalizing(Product::MAINTENANCE_PRIORITIES, $values('products', 'maintenance_priority'));
        $this->assertEqualsCanonicalizing(EquipmentUnit::STATUSES, $values('equipment_units', 'status'));
        $this->assertFalse(Product::where('type', Product::TYPE_EQUIPMENT)->whereNull('brand')->exists(), 'Equipo sin marca.');
        $this->assertFalse(Product::where('type', Product::TYPE_SCALE_MODEL)->whereNotNull('brand')->exists(), 'Maqueta con marca.');
        $this->assertFalse(Product::where('type', Product::TYPE_SUPPLY)->whereNotNull('codigo_activo')->exists(), 'Insumo con código de activo.');
        $this->assertTrue(EquipmentUnit::where('codigo_activo', 'AF-2024-00077-02')->exists());
        $this->assertTrue(EquipmentUnit::whereNull('serial_number')->exists());
        $this->assertTrue(EquipmentUnit::whereNotNull('next_maintenance_at')->exists());
        $this->assertTrue(Product::where('type', Product::TYPE_EQUIPMENT)->where('is_active', false)->exists());
        $this->assertTrue(Product::whereNull('career_id')->exists());
        $this->assertTrue(Product::whereNotNull('photo_path')->exists());
        $this->assertTrue(Product::whereNotNull('master_code')->exists());
        $loose = Cajon::where('codigo', EquipmentUnitService::LOOSE_CAJON)->withCount('equipmentUnits')->sole();
        $this->assertSame(['ALNET', null, 2], [$loose->location->code, $loose->estante_id, $loose->equipment_units_count]);
        foreach (Product::whereHas('units')->get() as $product) {
            $this->assertSame($product->barcode, $product->unit_code_base, $product->name);
        }

        // Maquetas armadas por INACAP: cada una con sus equipos e insumos; historial de insumos devueltos y gastados.
        $lan = EquipmentUnit::whereHas('product', fn ($q) => $q->where('name', 'Maqueta de red LAN empresarial'))->get();
        $this->assertCount(3, $lan);
        $this->assertTrue($lan->every(fn (EquipmentUnit $u) => $u->components()->count() === 3 && $u->supplies()->exists()));
        $this->assertEqualsCanonicalizing(ScaleModelSupply::OUTCOMES, $values('scale_model_supplies', 'removal_outcome'));

        // Presupuesto realista: 2025 cerrado y 2026 por área, consumido en parte por compras facturadas durante el año.
        $this->assertSame(3, AnnualBudget::where('year', 2025)->count());
        foreach (AnnualBudget::where('year', 2026)->get() as $budget) {
            $used = $budget->initial_amount - $budget->available_amount;
            $this->assertGreaterThan(0.2, $used / $budget->initial_amount, 'Presupuesto casi sin uso.');
            $this->assertGreaterThan(0, $budget->available_amount);
        }

        // Préstamos de los tres pañoles: cola, en proceso, atrasados y la cuenta de presentación.
        $this->assertSame(3, Loan::distinct()->count('storeroom_id'));
        $this->assertEqualsCanonicalizing(Loan::STATUSES, $values('loans', 'status'));
        $this->assertGreaterThanOrEqual(5, Loan::where('status', Loan::STATUS_PENDING)->where('type', Loan::TYPE_REMOTE)->count());
        $this->assertSame(0, Loan::where('type', Loan::TYPE_DIRECT)->whereNot('status', Loan::STATUS_PROCESSED)->count());
        $this->assertGreaterThanOrEqual(3, Loan::where('status', Loan::STATUS_PROCESSED)->whereNull('returned_at')->where('due_date', '<', today())->count());
        $this->assertGreaterThanOrEqual(4, Loan::whereHas('requester', fn ($q) => $q->where('email', config('sgia.seed_teacher_email')))->count());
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
        $this->assertGreaterThanOrEqual(4, IncidentReport::whereHas('reporter', fn ($q) => $q->where('email', config('sgia.seed_teacher_email')))->count());

        // Mantenciones y documentos.
        $this->assertEqualsCanonicalizing(MaintenanceRecord::STATUSES, $values('maintenance_records', 'status'));
        $this->assertEqualsCanonicalizing(MaintenanceRecord::TYPES, $values('maintenance_records', 'maintenance_type'));
        $this->assertEqualsCanonicalizing(MaintenanceRecord::MODES, $values('maintenance_records', 'execution_mode'));
        $this->assertEqualsCanonicalizing(MaintenanceRecord::RESULTS, $values('maintenance_records', 'result'));
        $this->assertTrue(MaintenanceRecord::where('status', MaintenanceRecord::STATUS_IN_PROGRESS)->whereNotNull('incident_report_id')->exists());
        $this->assertTrue(MaintenanceRecord::where('rev_c_approved', true)->where('applies_recf', true)->whereNotNull('purchase_order_number')->exists());
        $this->assertEqualsCanonicalizing(MaintenanceDocument::TYPES, $values('maintenance_documents', 'document_type'));
        $this->assertTrue(MaintenanceDocument::where('valid_until', '<', today())->exists());

        // Compras: solicitudes en cada etapa, facturas en cada estado (directa e histórica) con su archivo, y la defensa.
        $this->assertEqualsCanonicalizing(PurchaseRequestStateMachine::STATUSES, PurchaseRequest::distinct()->pluck('status')->all());
        $this->assertEqualsCanonicalizing(InvoiceIntake::STATUSES, $values('invoice_intakes', 'status'));
        $this->assertTrue(InvoiceIntake::where('without_purchase', true)->where('status', InvoiceIntake::STATUS_CONFIRMED)->exists());
        $this->assertTrue(InvoiceIntake::where('is_historical', true)->exists());
        foreach (InvoiceIntake::pluck('pdf_path') as $path) {
            Storage::disk('local')->assertExists($path);
        }
        $defensa = Product::whereIn('name', array_keys(DemoSeeder::DEFENSA))->get();
        $this->assertCount(count(DemoSeeder::DEFENSA), $defensa);
        $this->assertTrue($defensa->every(fn (Product $p) => $p->quantity <= $p->stock_minimo));

        // Personas y accesos: estudiantes con RUT válido (algunos inactivos), un docente inactivo, Monitoreo con datos.
        $this->assertTrue(Student::all()->every(fn (Student $s) => ChileanRut::isValid($s->rut)));
        $this->assertGreaterThan(0, Student::where('is_active', false)->count());
        $this->assertSame(1, User::withRole(User::ROLE_TEACHER)->where('is_active', false)->count());
        $this->assertGreaterThan(0, LoginRecord::count());
        $this->assertGreaterThan(0, FailedLogin::where('reason', FailedLogin::REASON_THROTTLED)->count());

        // La API lee lo sembrado (antes `/novedades` daba 500 por `problems` mal formados).
        Sanctum::actingAs(User::where('email', config('sgia.seed_director_email'))->firstOrFail());
        $this->getJson('/api/incident-reports?per_page=100')->assertOk()
            ->assertJsonStructure(['data' => [['problems' => [['type', 'description', 'label']]]]]);

        // Con la BD ya sembrada, volver a correrlo solo deja otra vez la defensa con el stock bajo.
        Product::whereIn('name', array_keys(DemoSeeder::DEFENSA))->update(['quantity' => 99]);
        $products = Product::count();
        $this->seed(DemoSeeder::class);
        $this->assertSame($products, Product::count());
        $this->assertSame(2, Product::where('name', 'Sensor ultrasónico de distancia')->value('quantity'));
    }
}
