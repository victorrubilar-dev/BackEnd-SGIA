<?php

namespace Tests\Feature;

use App\Models\EquipmentUnit;
use App\Models\IncidentReport;
use App\Models\MaintenanceRecord;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ExtractsPdfText;
use Tests\TestCase;

class TechnicalSheetTest extends TestCase
{
    use DatabaseTransactions;
    use ExtractsPdfText;

    protected User $teacher;

    protected User $director;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create([
            'email' => 'pro_ficha_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_TEACHER,
            'is_active' => true,
        ]);

        $this->director = User::factory()->create([
            'email' => 'dir_ficha_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_DIRECTOR,
            'is_active' => true,
        ]);

        $this->product = Product::factory()->create([
            'name' => 'Multimetro Digital Fluke',
            'barcode' => 'SGIA-7777000111',
        ]);
    }

    /**
     * Extrae el contenido de texto de los streams de un PDF (por si vienen
     * comprimidos con deflate), para poder asertar el contenido real.
     */
    public function test_guest_cannot_download_technical_sheet(): void
    {
        $response = $this->getJson("/api/equipment/{$this->product->id}/technical-sheet");

        $response->assertStatus(401);
    }

    public function test_any_authenticated_user_can_download_technical_sheet_pdf(): void
    {
        Sanctum::actingAs($this->teacher);

        $response = $this->get("/api/equipment/{$this->product->id}/technical-sheet");

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString(
            'attachment',
            (string) $response->headers->get('Content-Disposition')
        );
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    public function test_technical_sheet_has_one_inacap_form_per_unit(): void
    {
        $first = EquipmentUnit::factory()->create(['product_id' => $this->product->id, 'serial_number' => 'SN-FLK-01']);
        EquipmentUnit::factory()->create(['product_id' => $this->product->id, 'serial_number' => 'SN-FLK-02']);
        MaintenanceRecord::factory()->create([
            'equipment_unit_id' => $first->id, 'maintenance_type' => 'correctiva', 'status' => 'finalizada',
            'finished_at' => '2025-02-12', 'activity_description' => 'Cambio de fusible',
        ]);

        Sanctum::actingAs($this->director);

        $response = $this->get("/api/equipment/{$this->product->id}/technical-sheet")->assertOk();

        $text = $this->pdfText((string) $response->getContent());
        $this->assertSame(2, substr_count($text, 'FICHA DE REGISTRO DE MANTENIMIENTO DE EQUIPO'));
        $this->assertStringContainsString('Multimetro Digital Fluke', $text);
        $this->assertStringContainsString('SN-FLK-01', $text);
        $this->assertStringContainsString('SN-FLK-02', $text);
        $this->assertStringContainsString('12/febrero/2025', $text);
        $this->assertStringContainsString('Cambio de fusible', $text);
    }

    public function test_technical_sheet_of_product_without_units_is_a_single_form(): void
    {
        Sanctum::actingAs($this->director);

        $text = $this->pdfText((string) $this->get("/api/equipment/{$this->product->id}/technical-sheet")->assertOk()->getContent());

        $this->assertSame(1, substr_count($text, 'FICHA DE REGISTRO DE MANTENIMIENTO DE EQUIPO'));
    }

    public function test_teacher_only_sees_their_own_reports_in_unit_life_sheet(): void
    {
        $unit = EquipmentUnit::factory()->create(['product_id' => $this->product->id]);
        $otherTeacher = User::factory()->create(['role' => User::ROLE_TEACHER, 'is_active' => true]);
        foreach (['Novedad propia' => $this->teacher, 'Novedad ajena' => $otherTeacher] as $title => $reporter) {
            IncidentReport::factory()->create([
                'product_id' => $this->product->id,
                'equipment_unit_id' => $unit->id,
                'reported_by' => $reporter->id,
                'title' => $title,
            ]);
        }

        Sanctum::actingAs($this->teacher);

        foreach (["/api/equipment-units/{$unit->id}/technical-sheet"] as $url) {
            $text = $this->pdfText((string) $this->get($url)->assertOk()->getContent());

            $this->assertStringContainsString('Novedad propia', $text);
            $this->assertStringNotContainsString('Novedad ajena', $text);
            // El CSS del PDF deja los títulos en mayúsculas.
            $this->assertStringContainsString('Mis informes', $text);
        }
    }

    public function test_teacher_without_reports_sees_no_reports_of_others_in_life_sheet(): void
    {
        $unit = EquipmentUnit::factory()->create(['product_id' => $this->product->id]);
        IncidentReport::factory()->create([
            'product_id' => $this->product->id,
            'equipment_unit_id' => $unit->id,
            'title' => 'Novedad ajena',
        ]);

        Sanctum::actingAs($this->teacher);

        foreach (["/api/equipment-units/{$unit->id}/technical-sheet"] as $url) {
            $text = $this->pdfText((string) $this->get($url)->assertOk()->getContent());

            $this->assertStringNotContainsString('Novedad ajena', $text);
            $this->assertStringContainsString('No has reportado', $text);
        }
    }

    public function test_staff_sees_all_reports_in_unit_life_sheet(): void
    {
        $unit = EquipmentUnit::factory()->create(['product_id' => $this->product->id]);
        IncidentReport::factory()->create([
            'product_id' => $this->product->id,
            'equipment_unit_id' => $unit->id,
            'reported_by' => $this->teacher->id,
            'title' => 'Novedad del docente',
        ]);
        $staff = [
            $this->director,
            User::factory()->create(['role' => User::ROLE_WAREHOUSE, 'is_active' => true]),
        ];

        foreach ($staff as $user) {
            Sanctum::actingAs($user);

            foreach (["/api/equipment-units/{$unit->id}/technical-sheet"] as $url) {
                $text = $this->pdfText((string) $this->get($url)->assertOk()->getContent());

                $this->assertStringContainsString('Novedad del docente', $text);
            }
        }
    }

    public function test_technical_sheet_returns_404_for_unknown_equipment(): void
    {
        Sanctum::actingAs($this->director);

        $this->getJson('/api/equipment/9999999/technical-sheet')->assertStatus(404);
    }

    public function test_reports_of_equipment_are_listed_as_json(): void
    {
        IncidentReport::factory()->create(['product_id' => $this->product->id]);
        IncidentReport::factory()->create(['product_id' => $this->product->id]);
        // Informe de OTRO equipo: no debe aparecer en la hoja de vida.
        IncidentReport::factory()->create();

        Sanctum::actingAs($this->director);

        $response = $this->getJson("/api/equipment/{$this->product->id}/reports");

        $response->assertStatus(200);
        $response->assertJsonCount(2, 'data');
        $response->assertJsonStructure([
            'data' => [['id', 'code', 'description', 'severity', 'severity_label', 'status']],
            'links',
            'meta',
        ]);
    }

    public function test_reports_can_be_filtered_by_severity(): void
    {
        IncidentReport::factory()->create([
            'product_id' => $this->product->id,
            'severity' => IncidentReport::SEVERITY_HIGH,
        ]);
        IncidentReport::factory()->create([
            'product_id' => $this->product->id,
            'severity' => IncidentReport::SEVERITY_LOW,
        ]);

        Sanctum::actingAs($this->director);

        $response = $this->getJson("/api/equipment/{$this->product->id}/reports?severity=critica");

        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
    }

    public function test_reports_of_equipment_can_be_downloaded_as_pdf(): void
    {
        IncidentReport::factory()->create([
            'product_id' => $this->product->id,
            'title' => 'Cable danado',
        ]);

        Sanctum::actingAs($this->director);

        $response = $this->get("/api/equipment/{$this->product->id}/reports?format=pdf");

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());

        $text = $this->pdfText((string) $response->getContent());
        $this->assertStringContainsString('Cable danado', $text);
        $this->assertStringContainsString('Multimetro Digital Fluke', $text);
    }

    public function test_empty_reports_download_as_pdf_is_still_valid(): void
    {
        Sanctum::actingAs($this->director);

        $response = $this->get("/api/equipment/{$this->product->id}/reports?format=pdf");

        $response->assertStatus(200);
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    public function test_teacher_cannot_list_reports_of_equipment(): void
    {
        Sanctum::actingAs($this->teacher);

        $this->getJson("/api/equipment/{$this->product->id}/reports")->assertStatus(403);
    }

    public function test_warehouse_can_list_reports_of_equipment(): void
    {
        $warehouse = User::factory()->create([
            'email' => 'pan_ficha_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_WAREHOUSE,
            'is_active' => true,
        ]);

        Sanctum::actingAs($warehouse);

        $this->getJson("/api/equipment/{$this->product->id}/reports")->assertStatus(200);
    }
}
