<?php

namespace Tests\Feature;

use App\Models\EquipmentUnit;
use App\Models\IncidentReport;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\Product;
use App\Models\User;
use App\Services\EquipmentPdfService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ExtractsPdfText;
use Tests\TestCase;

/**
 * Hoja de vida por unidad: informes con unidad y foto, PDFs y filtros (plan Equipos, fase 8).
 */
class UnitLifeSheetTest extends TestCase
{
    use DatabaseTransactions;
    use ExtractsPdfText;

    private User $teacher;

    private User $warehouse;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->teacher = User::factory()->create(['role' => User::ROLE_TEACHER, 'is_active' => true]);
        $this->warehouse = User::factory()->create(['role' => User::ROLE_WAREHOUSE, 'is_active' => true]);
        $this->director = User::factory()->create(['role' => User::ROLE_DIRECTOR, 'is_active' => true]);
    }

    public function test_evidence_photo_is_private_and_downloadable_by_staff_and_owner(): void
    {
        $unit = EquipmentUnit::factory()->create();
        Sanctum::actingAs($this->teacher);

        $id = $this->postJson('/api/incident-reports', [
            'subject' => 'Redes',
            'location_id' => Location::factory()->create()->id,
            'problems' => [['type' => 'falla_equipo', 'description' => 'Pantalla rota.']],
            'signature' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
            'equipment_code' => $unit->code,
            'evidence_photo' => UploadedFile::fake()->create('foto.jpg', 100, 'image/jpeg'),
        ])->assertCreated()->assertJsonPath('data.has_evidence_photo', true)->assertJsonPath('data.equipment_unit_id', $unit->id)->json('data.id');

        $report = IncidentReport::findOrFail($id);
        Storage::disk('local')->assertExists($report->evidence_photo_path);
        Storage::disk('public')->assertMissing($report->evidence_photo_path);

        // El docente dueño y el personal la descargan; otro docente no.
        $this->get("/api/incident-reports/{$id}/evidence-photo")->assertOk();
        Sanctum::actingAs($this->director);
        $this->get("/api/incident-reports/{$id}/evidence-photo")->assertOk();
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_TEACHER, 'is_active' => true]));
        $this->get("/api/incident-reports/{$id}/evidence-photo")->assertForbidden();

        Sanctum::actingAs($this->director);
        $noPhoto = IncidentReport::factory()->create(['product_id' => $unit->product_id, 'equipment_unit_id' => $unit->id]);
        $this->getJson("/api/incident-reports/{$noPhoto->id}/evidence-photo")->assertNotFound();

        // Queda en la hoja de vida de la unidad.
        $this->getJson("/api/equipment-units/{$unit->id}/reports")->assertOk()->assertJsonPath('data.0.id', $id);
    }

    public function test_global_list_filters_by_unit_and_request_type(): void
    {
        $unit = EquipmentUnit::factory()->create();
        $other = EquipmentUnit::factory()->create();
        $a = IncidentReport::factory()->create(['product_id' => $unit->product_id, 'equipment_unit_id' => $unit->id, 'request_type' => 'mantencion']);
        IncidentReport::factory()->create(['product_id' => $other->product_id, 'equipment_unit_id' => $other->id]);
        Sanctum::actingAs($this->director);

        $this->getJson("/api/incident-reports?equipment_unit_id={$unit->id}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $a->id);
        $this->getJson("/api/incident-reports?request_type=mantencion&equipment_unit_id={$unit->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/incident-reports?request_type=reposicion&equipment_unit_id={$unit->id}")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_unit_reports_endpoint_returns_json_and_pdf(): void
    {
        $unit = EquipmentUnit::factory()->create(['code' => 'EQP-IC-000321']);
        $other = EquipmentUnit::factory()->create(['product_id' => $unit->product_id]);
        IncidentReport::factory()->count(2)->create(['product_id' => $unit->product_id, 'equipment_unit_id' => $unit->id]);
        IncidentReport::factory()->create(['product_id' => $unit->product_id, 'equipment_unit_id' => $other->id]);

        Sanctum::actingAs($this->teacher);
        $this->getJson("/api/equipment-units/{$unit->id}/reports")->assertForbidden();

        Sanctum::actingAs($this->director);
        $this->getJson("/api/equipment-units/{$unit->id}/reports")->assertOk()->assertJsonCount(2, 'data');

        $response = $this->get("/api/equipment-units/{$unit->id}/reports?format=pdf")->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('informes-EQP-IC-000321.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_unit_technical_sheet_pdf_includes_history(): void
    {
        $product = Product::factory()->create(['name' => 'Osciloscopio Rigol', 'maintenance_priority' => 'A', 'maintenance_frequency_months' => 12]);
        $unit = EquipmentUnit::factory()->create([
            'product_id' => $product->id, 'code' => 'EQP-IC-000654', 'serial_number' => 'SN-OSC-9',
            'next_maintenance_at' => '2027-03-15',
        ]);
        $loan = Loan::factory()->processed()->create(['borrower_name' => 'Docente Prestatario']);
        LoanItem::create(['loan_id' => $loan->id, 'product_id' => $product->id, 'name' => 'x', 'quantity' => 1])->units()->attach($unit->id);
        MaintenanceRecord::factory()->create([
            'equipment_unit_id' => $unit->id, 'maintenance_type' => 'calibracion',
            'activity_description' => 'Ajuste de cero en canal 1', 'purchase_order_number' => 'OC-4521',
        ]);
        IncidentReport::factory()->create(['product_id' => $product->id, 'equipment_unit_id' => $unit->id, 'title' => 'Falla en canal 2']);

        Sanctum::actingAs($this->teacher);
        $response = $this->get("/api/equipment-units/{$unit->id}/technical-sheet")->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('hoja-de-vida-EQP-IC-000654.pdf', $response->headers->get('Content-Disposition'));
        $text = $this->pdfText($response->getContent());
        $this->assertStringContainsString('Ajuste de cero en canal 1', $text);
        $this->assertStringContainsString('OC-4521', $text);

        $this->getJson('/api/equipment-units/999999/technical-sheet')->assertNotFound();
    }

    public function test_unit_maintenance_sheet_uses_inacap_form(): void
    {
        $product = Product::factory()->create(['name' => 'Calibrador de Presión 3', 'area' => 'Automatización']);
        $unit = EquipmentUnit::factory()->create(['product_id' => $product->id, 'code' => 'EQP-IC-000777', 'codigo_activo' => '08-000000445359']);
        MaintenanceRecord::factory()->create([
            'equipment_unit_id' => $unit->id, 'maintenance_type' => 'preventiva', 'status' => 'finalizada', 'finished_at' => '2023-02-23',
            'rev_a_approved' => true, 'rev_b_approved' => false, 'rev_c_approved' => true, 'pfg_approved' => true,
            'activity_description' => 'Limpieza de sensores y ajuste de cero',
        ]);
        MaintenanceRecord::factory()->create([
            'equipment_unit_id' => $unit->id, 'maintenance_type' => 'preventiva', 'status' => 'finalizada', 'finished_at' => '2024-01-29',
            'activity_description' => null, 'technical_notes' => 'Prueba de funcionamiento sin observaciones',
        ]);
        MaintenanceRecord::factory()->create([
            'equipment_unit_id' => $unit->id, 'maintenance_type' => 'correctiva', 'status' => 'anulada', 'finished_at' => '2024-01-24',
            'activity_description' => 'Registro anulado',
        ]);

        Sanctum::actingAs($this->teacher);
        $response = $this->get("/api/equipment-units/{$unit->id}/maintenance-sheet")->assertOk();

        $this->assertStringContainsString('ficha-tecnica-EQP-IC-000777.pdf', $response->headers->get('Content-Disposition'));
        $text = $this->pdfText($response->getContent());
        $this->assertStringContainsString('FICHA DE REGISTRO DE MANTENIMIENTO DE EQUIPO', $text);
        $this->assertStringContainsString('08-000000445359', $text);
        $this->assertStringContainsString('23/febrero/2023', $text);
        $this->assertStringContainsString('REV-A , REV-C , PRFG', $text);
        $this->assertStringContainsString('Limpieza de sensores y ajuste de cero', $text);
        $this->assertStringContainsString('Prueba de funcionamiento sin observaciones', $text);
        $this->assertStringContainsString('Interno', $text);
        $this->assertStringNotContainsString('Registro anulado', $text);
    }

    public function test_product_technical_sheet_lists_units(): void
    {
        $unit = EquipmentUnit::factory()->create(['code' => 'EQP-IC-000987']);
        Sanctum::actingAs($this->teacher);

        $response = $this->get("/api/equipment/{$unit->product_id}/technical-sheet")->assertOk();

        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_life_sheet_includes_the_optional_product_photo(): void
    {
        $equipo = Product::factory()->create(['name' => 'Calibrador de presión']);
        $unit = EquipmentUnit::factory()->create(['product_id' => $equipo->id]);
        $pdf = app(EquipmentPdfService::class);
        Sanctum::actingAs($this->warehouse);

        // Sin foto: las fichas se generan igual y sin imagen.
        $this->assertStringNotContainsString('data:image', $pdf->unitTechnicalSheetView($unit)->render());

        foreach ([$equipo] as $product) {
            $path = "products/photos/{$product->id}.png";
            Storage::disk('local')->put($path, UploadedFile::fake()->image('foto.png', 40, 40)->getContent());
            $product->forceFill(['photo_path' => $path])->save();
        }

        $this->assertStringContainsString('data:image/png;base64', $pdf->unitTechnicalSheetView($unit->fresh())->render());
        $this->assertStringContainsString('/Subtype /Image', $this->get("/api/equipment-units/{$unit->id}/technical-sheet")->assertOk()->getContent());
    }
}
