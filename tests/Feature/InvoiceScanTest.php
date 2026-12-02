<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\User;
use App\Services\TextractExpenseReader;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\Textract\TextractClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsProductPayload;
use Tests\Concerns\FakesOcrTsv;
use Tests\TestCase;

class InvoiceScanTest extends TestCase
{
    use BuildsProductPayload;
    use DatabaseTransactions;
    use FakesOcrTsv;

    protected User $admin;

    protected User $director;

    protected User $warehouse;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'email' => 'admin_inv_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->director = User::factory()->create([
            'email' => 'dir_inv_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_DIRECTOR,
            'is_active' => true,
        ]);

        $this->warehouse = User::factory()->create([
            'email' => 'wh_inv_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_WAREHOUSE,
            'is_active' => true,
        ]);

        $this->teacher = User::factory()->create([
            'email' => 'teach_inv_'.uniqid().'@inacap.cl',
            'role' => User::ROLE_TEACHER,
            'is_active' => true,
        ]);
    }

    public function test_guest_cannot_scan_invoice(): void
    {
        $file = UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf');

        $this->postJson('/api/invoices/scan', [
            'invoice_file' => $file,
        ])->assertStatus(401);
    }

    public function test_warehouse_and_teacher_cannot_scan_invoice(): void
    {
        $file = UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf');

        Sanctum::actingAs($this->warehouse);
        $this->postJson('/api/invoices/scan', ['invoice_file' => $file])->assertStatus(403);

        Sanctum::actingAs($this->teacher);
        $this->postJson('/api/invoices/scan', ['invoice_file' => $file])->assertStatus(403);
    }

    private const INVOICE_TEXT = <<<'TXT'
Comercial ElectroChile S.A.            R.U.T.: 76.123.456-7
Av. Alemania 123, Temuco               FACTURA ELECTRONICA N° 4521
S.I.I. - TEMUCO

Descripcion                     Cant      Precio        Total
Osciloscopio Digital 100MHz        5     250.000    1.250.000
Generador de Funciones 25MHz       4     $180.000     $720.000
Neto                                              1.970.000
TXT;

    public function test_director_can_scan_invoice_and_receive_draft_products(): void
    {
        Supplier::factory()->create(['name' => 'Comercial ElectroChile S.A.']);
        Process::fake(['*pdftotext*' => Process::result(self::INVOICE_TEXT)]);

        foreach ([$this->director] as $user) {
            Sanctum::actingAs($user);

            $this->postJson('/api/invoices/scan', [
                'invoice_file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
            ])->assertOk()
                ->assertJsonPath('invoice_number', '4521')
                ->assertJsonPath('supplier_name', 'Comercial ElectroChile S.A.')
                ->assertJsonPath('draft_products', [
                    ['name' => 'Osciloscopio Digital 100MHz', 'quantity' => 5, 'unit_price' => 250000, 'area' => null],
                    ['name' => 'Generador de Funciones 25MHz', 'quantity' => 4, 'unit_price' => 180000, 'area' => null],
                ]);
        }
    }

    public function test_textract_uses_instance_role_without_keys(): void
    {
        config([
            'services.ocr.driver' => 'textract',
            'services.textract.key' => null,
            'services.textract.secret' => null,
            'services.textract.instance_role' => true,
        ]);

        $this->assertTrue(app(TextractExpenseReader::class)->isConfigured());
    }

    private function fakeTextract(Result|AwsException $response): void
    {
        config([
            'services.ocr.driver' => 'textract',
            'services.textract.key' => 'test',
            'services.textract.secret' => 'test',
        ]);

        $this->app->instance(TextractClient::class, new TextractClient([
            'version' => '2018-06-27',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => new MockHandler([$response]),
        ]));
    }

    private function expenseResult(): Result
    {
        $field = fn (string $type, string $text) => ['Type' => ['Text' => $type], 'ValueDetection' => ['Text' => $text]];

        return new Result(['ExpenseDocuments' => [[
            'SummaryFields' => [
                $field('INVOICE_RECEIPT_ID', 'N° 4521'),
                $field('VENDOR_NAME', 'Comercial ElectroChile S.A.'),
            ],
            'LineItemGroups' => [['LineItems' => [
                ['LineItemExpenseFields' => [$field('ITEM', 'Osciloscopio Digital 100MHz'), $field('QUANTITY', '5'), $field('UNIT_PRICE', '$250.000'), $field('PRICE', '$1.250.000')]],
                ['LineItemExpenseFields' => [$field('ITEM', 'Generador de Funciones 25MHz'), $field('QUANTITY', '4'), $field('PRICE', '720.000')]],
                ['LineItemExpenseFields' => [$field('ITEM', 'Flete')]],
            ]]],
        ]]]);
    }

    public function test_textract_driver_returns_structured_draft(): void
    {
        Supplier::factory()->create(['name' => 'Comercial ElectroChile S.A.']);
        $this->fakeTextract($this->expenseResult());
        Process::fake();
        Sanctum::actingAs($this->director);

        $this->postJson('/api/invoices/scan', [
            'invoice_file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
        ])->assertOk()
            ->assertJsonPath('invoice_number', '4521')
            ->assertJsonPath('supplier_name', 'Comercial ElectroChile S.A.')
            ->assertJsonPath('draft_products', [
                ['name' => 'Osciloscopio Digital 100MHz', 'quantity' => 5, 'unit_price' => 250000, 'area' => null],
                ['name' => 'Generador de Funciones 25MHz', 'quantity' => 4, 'unit_price' => 180000, 'area' => null],
            ]);

        Process::assertNothingRan();
    }

    public function test_textract_failure_falls_back_to_local_reader(): void
    {
        $this->fakeTextract(new AwsException('The security token included in the request is expired', new Command('AnalyzeExpense'), ['code' => 'ExpiredTokenException']));
        Process::fake(['*pdftotext*' => Process::result(self::INVOICE_TEXT)]);
        Sanctum::actingAs($this->director);

        $this->postJson('/api/invoices/scan', [
            'invoice_file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
        ])->assertOk()->assertJsonPath('invoice_number', '4521');

        Process::assertRan(fn ($process) => $process->command[0] === 'pdftotext');
    }

    public function test_image_invoice_goes_through_tesseract(): void
    {
        Process::fake(['*tesseract*' => Process::result(self::INVOICE_TEXT)]);
        Sanctum::actingAs($this->director);

        $this->postJson('/api/invoices/scan', [
            'invoice_file' => UploadedFile::fake()->create('factura.jpg', 50, 'image/jpeg'),
        ])->assertOk()->assertJsonPath('invoice_number', '4521');

        Process::assertRan(fn ($process) => $process->command[0] === 'tesseract');
    }

    public function test_scanned_pdf_falls_back_to_tesseract(): void
    {
        Process::fake([
            '*pdftotext*' => Process::result(''),
            '*pdftoppm*' => Process::result(''),
        ]);
        Sanctum::actingAs($this->director);

        $this->postJson('/api/invoices/scan', [
            'invoice_file' => UploadedFile::fake()->create('escaneo.pdf', 100, 'application/pdf'),
        ])->assertOk()->assertJsonPath('draft_products', []);

        Process::assertRan(fn ($process) => $process->command[0] === 'pdftoppm' && in_array('300', $process->command, true));
    }

    /** Factura con código, descuento y una descripción en dos líneas: la regex por línea no saca ningún ítem. */
    private const TABLE_TEXT = <<<'TXT'
    Comercial ElectroChile S.A.                     R.U.T.: 76.123.456-7
                                                    FACTURA ELECTRONICA N° 4521
    Codigo     Descripcion                   Cant.    Precio Unitario    Dcto       Total
    OSC-100    Osciloscopio Digital 100MHz     5         250.000           0    1.250.000
               2 canales con sondas
    GEN-25     Generador de Funciones          4        $180.000      20.000     $700.000
    Monto Neto                                                                1.950.000
    TXT;

    public function test_image_invoice_table_is_read_by_columns(): void
    {
        Process::fake(['*tesseract*' => Process::result($this->ocrTsv(self::TABLE_TEXT))]);
        Sanctum::actingAs($this->director);

        $this->postJson('/api/invoices/scan', [
            'invoice_file' => UploadedFile::fake()->create('factura.jpg', 50, 'image/jpeg'),
        ])->assertOk()
            ->assertJsonPath('invoice_number', '4521')
            ->assertJsonPath('supplier_name', 'Comercial ElectroChile S.A.')
            ->assertJsonPath('draft_products', [
                ['name' => 'Osciloscopio Digital 100MHz 2 canales con sondas', 'quantity' => 5, 'unit_price' => 250000, 'area' => null],
                ['name' => 'Generador de Funciones', 'quantity' => 4, 'unit_price' => 175000, 'area' => null],
            ]);

        Process::assertRan(fn ($process) => $process->command[0] === 'tesseract' && end($process->command) === 'tsv');
    }

    /** Foto chica (como las de WhatsApp) creada con GD; el test se salta sin GD. */
    private function smallPhoto(): UploadedFile
    {
        if (! function_exists('imagescale')) {
            $this->markTestSkipped('Requiere la extensión GD (instalada en el servidor).');
        }

        $path = tempnam(sys_get_temp_dir(), 'foto').'.jpg';
        imagejpeg(imagecreatetruecolor(600, 800), $path);

        return new UploadedFile($path, 'foto.jpg', 'image/jpeg', null, true);
    }

    public function test_small_photo_without_items_is_read_again_enlarged(): void
    {
        $calls = 0;
        Process::fake(function ($process) use (&$calls) {
            $calls++;

            // Primera lectura: folio y proveedor, pero la tabla no cuadra. Segunda (ampliada): la tabla.
            return Process::result($this->ocrTsv($calls === 1 ? "FACTURA ELECTRONICA N° 4521\nCodigo  Descripcion  Cant.  Precio  Total" : self::TABLE_TEXT));
        });
        Sanctum::actingAs($this->director);

        $this->postJson('/api/invoices/scan', ['invoice_file' => $this->smallPhoto()])
            ->assertOk()
            ->assertJsonPath('invoice_number', '4521')
            ->assertJsonCount(2, 'draft_products')
            ->assertJsonPath('draft_products.1.unit_price', 175000);

        $this->assertSame(2, $calls);
    }

    public function test_small_photo_with_items_is_read_once(): void
    {
        $calls = 0;
        Process::fake(function () use (&$calls) {
            $calls++;

            return Process::result($this->ocrTsv(self::TABLE_TEXT));
        });
        Sanctum::actingAs($this->director);

        $this->postJson('/api/invoices/scan', ['invoice_file' => $this->smallPhoto()])->assertOk()->assertJsonCount(2, 'draft_products');

        $this->assertSame(1, $calls);
    }

    public function test_digital_pdf_is_read_as_tsv(): void
    {
        Process::fake(['*pdftotext*' => Process::result($this->ocrTsv(self::TABLE_TEXT))]);
        Sanctum::actingAs($this->director);

        $this->postJson('/api/invoices/scan', [
            'invoice_file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
        ])->assertOk()->assertJsonCount(2, 'draft_products');

        Process::assertRan(fn ($process) => $process->command[0] === 'pdftotext' && $process->command[1] === '-tsv');
        Process::assertNotRan(fn ($process) => in_array('-layout', $process->command, true));
    }

    public function test_pdftotext_without_tsv_support_falls_back_to_layout(): void
    {
        Process::fake(fn ($process) => in_array('-tsv', $process->command, true)
            ? Process::result('', 'Syntax Error: unknown option -tsv', 99)
            : Process::result(self::INVOICE_TEXT));
        Sanctum::actingAs($this->director);

        $this->postJson('/api/invoices/scan', [
            'invoice_file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
        ])->assertOk()
            ->assertJsonPath('invoice_number', '4521')
            ->assertJsonCount(2, 'draft_products');

        Process::assertRan(fn ($process) => in_array('-layout', $process->command, true));
    }

    public function test_scan_returns_503_when_ocr_binary_fails(): void
    {
        Process::fake(['*' => Process::result('', 'command not found', 127)]);
        Sanctum::actingAs($this->director);

        $this->postJson('/api/invoices/scan', [
            'invoice_file' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
        ])->assertStatus(503);
    }

    public function test_json_files_are_no_longer_accepted(): void
    {
        Sanctum::actingAs($this->director);

        $this->postJson('/api/invoices/scan', [
            'invoice_file' => UploadedFile::fake()->createWithContent('factura.json', '{"items":[]}'),
        ])->assertStatus(422)->assertJsonValidationErrors('invoice_file');
    }

    public function test_director_can_confirm_draft_and_create_product(): void
    {
        Sanctum::actingAs($this->director);

        $supplier = Supplier::factory()->create(['name' => 'Proveedor Confirmado S.A.']);

        $response = $this->postJson('/api/products', [
            ...$this->unitPayload(),
            'name' => 'Generador de Señales Digital Confirmado',
            'quantity' => 8,
            'supplier_id' => $supplier->id,
            'area' => 'Electrónica',
            'stock_minimo' => 4,
        ]);

        $response->assertStatus(201);
        $response->assertJson([
            'data' => [
                'name' => 'Generador de Señales Digital Confirmado',
                'quantity' => 8,
                'supplier_id' => $supplier->id,
                'area' => 'Electrónica',
            ],
        ]);

        $productId = $response->json('data.id');

        // Test PATCH /api/products/{id}
        $updateResponse = $this->patchJson('/api/products/'.$productId, [
            'name' => 'Generador de Señales Digital Modificado',
        ]);
        $updateResponse->assertStatus(200);
        $updateResponse->assertJsonFragment(['name' => 'Generador de Señales Digital Modificado']);

        // Test PATCH /api/products/{id}/status
        $statusResponse = $this->patchJson('/api/products/'.$productId.'/status', [
            'is_active' => false,
        ]);
        $statusResponse->assertStatus(200);
        $statusResponse->assertJson([
            'message' => 'Estado de producto actualizado exitosamente.',
            'product' => [
                'id' => $productId,
                'is_active' => false,
            ],
        ]);
    }
}
