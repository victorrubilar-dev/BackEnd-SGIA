<?php

namespace Tests\Feature;

use App\Services\InvoiceOcrService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Folio y emisor desde el texto del OCR (docs/plan-pruebas-ocr.md). */
class InvoiceOcrHeaderTest extends TestCase
{
    use DatabaseTransactions;

    private function parse(string $text): array
    {
        return app(InvoiceOcrService::class)->parse($text);
    }

    public function test_folio_on_the_lines_below_the_title(): void
    {
        $this->assertSame('1111', $this->parse("R.U.T.:71.111.222-3\nFACTURA ELECTRONICA\nNo 1111\nS.I.I. - TEMUCO")['invoice_number']);
        $this->assertSame('777', $this->parse("Despacho: Los Robles N° 0215, TEMUCO\nFACTURA ELECTRONICA\nN° 777")['invoice_number']);
    }

    public function test_an_address_number_is_not_a_folio(): void
    {
        $this->assertNull($this->parse("Comercial Sur\nDIRECCIÓN   Luis Duran N° 52150, TEMUCO")['invoice_number']);
        $this->assertNull($this->parse("Comercial Sur\nEntrega en Luis Duran N° 02150")['invoice_number']);
    }

    public function test_a_purchase_order_has_no_invoice_folio(): void
    {
        $text = "Orden de Compra IP8344\nEstado OC: Abierta\nFecha: 10-07-2026\nRAZÓN SOCIAL  ZETA\nN° 4521\nFacturar según datos del membrete";

        $this->assertNull($this->parse($text)['invoice_number']);
    }

    public function test_unregistered_supplier_is_the_legal_name_that_is_not_the_client(): void
    {
        $text = "R.U.T.: 11.111.111-1\nFACTURA ELECTRONICA\nN° 5\nFERRETERIA LOS ANDES LTDA.\nSEÑOR(ES): CORPORACION INSTITUTO PROFESIONAL INACAP SPA";

        $result = $this->parse($text);
        $this->assertSame('FERRETERIA LOS ANDES LTDA.', $result['supplier_name']);
        $this->assertNull($result['supplier_id']);
    }
}
