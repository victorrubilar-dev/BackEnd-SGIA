<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Services\SupplierDetector;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Emisor por RUT o nombre, tolerando errores de OCR (docs/plan-pruebas-ocr.md). */
class SupplierDetectorTest extends TestCase
{
    use DatabaseTransactions;

    private Supplier $hardware;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hardware = Supplier::factory()->create(['name' => 'Ferretería Quillagua Ltda.', 'rut' => '71.234.567-K', 'is_active' => true]);
        Supplier::factory()->create(['name' => 'Insumos Pehuenche SpA', 'rut' => '71.999.888-1', 'is_active' => true]);
    }

    private function detect(string $text): ?int
    {
        return app(SupplierDetector::class)->detect($text)?->id;
    }

    public function test_by_rut_with_ocr_errors(): void
    {
        $this->assertSame($this->hardware->id, $this->detect("R.U.T.: 71.234.567-K\nFACTURA ELECTRONICA"));
        $this->assertSame($this->hardware->id, $this->detect('FACTURA 71.234.561-K'), 'un dígito distinto');
        $this->assertSame($this->hardware->id, $this->detect('A.UT:71.204.561:K'), 'dos dígitos, «:» por guion, en línea rotulada');
        $this->assertSame($this->hardware->id, $this->detect('|  Ru    712345670 SALAR'), 'sin guion, rotulado');
    }

    public function test_does_not_guess(): void
    {
        $this->assertNull($this->detect('Despacho 71.204.561-K'), 'dos dígitos distintos sin rótulo');
        $this->assertNull($this->detect('CORPORACION INSTITUTO PROFESIONAL INACAP RUT: 87.152.900-0'));
        $this->assertNull($this->detect('Total 712345670'), 'número sin guion ni rótulo');

        Supplier::factory()->create(['name' => 'Otro Proveedor', 'rut' => '71.234.568-K', 'is_active' => true]);
        $this->assertNull($this->detect('R.U.T.: 71.234.569-K'), 'a un dígito de dos proveedores');
    }

    public function test_by_name_when_there_is_no_rut(): void
    {
        $this->assertSame($this->hardware->id, $this->detect('FERRETERIA QUILLAGUA LIMITADA'));
        $this->assertSame($this->hardware->id, $this->detect('eMail: ventas@ferreteriaquillagua.cl'), 'dentro del correo');
        $this->assertSame($this->hardware->id, $this->detect('FERRETFRIA del sur'), 'una letra mal leída');
        $this->assertNull($this->detect('Comercial Los Andes'));
    }

    public function test_inactive_suppliers_are_ignored(): void
    {
        $this->hardware->update(['is_active' => false]);

        $this->assertNull($this->detect('R.U.T.: 71.234.567-K'));
    }
}
