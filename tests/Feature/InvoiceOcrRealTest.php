<?php

namespace Tests\Feature;

use App\Models\User;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Lectura de tablas con los binarios reales (docs/lectura-tablas-ocr.md): una factura de ejemplo
 * generada con DomPDF se lee como PDF digital (`pdftotext -tsv`) y como imagen (Tesseract). Se salta
 * si falta `tesseract`, `pdftotext` o `pdftoppm`. No reemplaza la prueba con una factura real.
 */
#[Group('ocr-real')]
class InvoiceOcrRealTest extends TestCase
{
    use DatabaseTransactions;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['tesseract', 'pdftotext', 'pdftoppm'] as $binary) {
            if ((new ExecutableFinder)->find($binary) === null) {
                $this->markTestSkipped("Falta {$binary}.");
            }
        }

        $this->dir = sys_get_temp_dir().'/sgia-ocr-test-'.uniqid();
        File::makeDirectory($this->dir);

        $dompdf = new Dompdf;
        $dompdf->loadHtml(File::get(base_path('tests/fixtures/ocr/factura.html')));
        $dompdf->render();
        File::put($this->dir.'/factura.pdf', $dompdf->output());

        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_DIRECTOR, 'is_active' => true]));
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            File::deleteDirectory($this->dir);
        }

        parent::tearDown();
    }

    public function test_digital_pdf_table(): void
    {
        $this->scan($this->dir.'/factura.pdf', 'factura.pdf')
            ->assertJsonPath('draft_products', [
                ['name' => 'Osciloscopio Digital 100MHz 2 canales con sondas', 'quantity' => 5, 'unit_price' => 250000, 'area' => null],
                ['name' => 'Generador de Funciones 25MHz', 'quantity' => 4, 'unit_price' => 175000, 'area' => null],
                ['name' => 'Cable HDMI 2m', 'quantity' => 10, 'unit_price' => 3990, 'area' => null],
            ]);
    }

    public function test_image_table_through_tesseract(): void
    {
        $process = new Process(['pdftoppm', '-r', '300', '-l', '1', '-png', '-singlefile', $this->dir.'/factura.pdf', $this->dir.'/factura']);
        $process->mustRun();

        $products = $this->scan($this->dir.'/factura.png', 'factura.png')->json('draft_products');

        // La descripción del osciloscopio sale con errores de lectura; cantidades y precios deben ser exactos.
        $this->assertSame([[5, 250000], [4, 175000], [10, 3990]], array_map(fn (array $p) => [$p['quantity'], $p['unit_price']], $products));
        $this->assertSame('Cable HDMI 2m', $products[2]['name']);
    }

    private function scan(string $path, string $name): TestResponse
    {
        return $this->postJson('/api/invoices/scan', ['invoice_file' => new UploadedFile($path, $name, null, null, true)])
            ->assertOk()
            ->assertJsonPath('invoice_number', '4521')
            ->assertJsonPath('supplier_name', 'Comercial ElectroChile S.A.');
    }
}
