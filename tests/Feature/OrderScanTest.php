<?php

namespace Tests\Feature;

use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestQuotation;
use App\Models\User;
use App\Services\OrderReader;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Testing\File;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPurchaseRequests;
use Tests\TestCase;

/** Lectura de la OC antes de subirla: N° y comparación con la cotización elegida. */
class OrderScanTest extends TestCase
{
    use BuildsPurchaseRequests, DatabaseTransactions;

    /** Solicitud con «Tarjeta de interconexión Profibus» y «Cable UTP Cat6»; la elegida es de Zenner (RUT 33.333.333-3). */
    private function zennerRequest(): PurchaseRequest
    {
        $this->setUpPurchaseFlow();
        [$request, $quotationId] = $this->quotedRequest();
        $request->load('items.product');
        $request->items[0]->product->update(['name' => 'Tarjeta de interconexión Profibus']);
        $request->items[1]->product->update(['name' => 'Cable UTP Cat6']);
        $selected = PurchaseRequestQuotation::with('supplier')->findOrFail($quotationId);
        $selected->supplier->update(['name' => 'Zenner Tecnología SpA', 'rut' => '33.333.333-3']);
        PurchaseRequestQuotation::with('supplier')->whereKeyNot($quotationId)->where('purchase_request_id', $request->id)
            ->each(fn ($q, $i) => $q->supplier->update(['rut' => ['11.111.111-1', '22.222.222-2'][$i]]));

        return $request->fresh();
    }

    public function test_reads_inacap_order_numbers_and_does_not_guess(): void
    {
        $reader = app(OrderReader::class);

        $this->assertSame('IP8344', $reader->orderNumber("Orden de Compra 1P8344\nEstado OC: Abierta"));
        $this->assertSame('IPN614947', $reader->orderNumber("Orden de Compra Aprobada\nORDEN DE COMPRA IPN614947"));
        $this->assertNull($reader->orderNumber("Orden de Compra Aprobada\nincluir siempre número de Orden de compra."));
        $this->assertNull($reader->orderNumber('Factura electrónica N° 12345'));
    }

    public function test_matches_when_supplier_and_every_quoted_product_appear(): void
    {
        $request = $this->zennerRequest();
        $text = <<<'TXT'
        Orden de Compra IP8344
        RAZON SOCIAL   SOCIEDAD DE INVERSIONES EN TECNOLOGIA ZE
        R.U.T.         33333333-3
        1   TARJETA DE INTERCONEXION PROFIBUS     3.787.000,00
        2   CABLE UTP CAT6 5 M                       10.000,00
        TXT;

        $result = app(OrderReader::class)->compare($request, $text);

        $this->assertSame('IP8344', $result['order_number']);
        $this->assertTrue($result['supplier']['matches']);
        $this->assertSame('Zenner Tecnología SpA', $result['supplier']['expected']);
        $this->assertSame(['Tarjeta de interconexión Profibus', 'Cable UTP Cat6'], array_column($result['items'], 'product_name'));
        $this->assertNotContains(null, array_column($result['items'], 'detected_name'));
        $this->assertTrue($result['matches']);
    }

    public function test_an_order_of_another_purchase_does_not_match(): void
    {
        $request = $this->zennerRequest();
        // Otro proveedor contactado y otro producto: la OC es de otra compra.
        $text = "Orden de Compra IP9999\nR.U.T. 11.111.111-1\n1  NOTEBOOK LENOVO THINKPAD  900.000,00";

        $result = app(OrderReader::class)->compare($request, $text);

        $this->assertFalse($result['supplier']['matches']);
        $this->assertSame([null, null], array_column($result['items'], 'detected_name'));
        $this->assertFalse($result['matches']);

        // Mismo proveedor, pero falta un producto: tampoco cuadra.
        $partial = app(OrderReader::class)->compare($request, "R.U.T. 33333333-3\nTARJETA DE INTERCONEXION PROFIBUS");
        $this->assertTrue($partial['supplier']['matches']);
        $this->assertFalse($partial['matches']);
    }

    public function test_endpoint_does_not_persist_and_checks_role_and_file(): void
    {
        $request = $this->zennerRequest();
        $url = "/api/purchase-requests/{$request->id}/order/scan";

        $this->post($url, ['file' => File::fake()->image('oc.png')], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('order_number', null)
            ->assertJsonPath('matches', false)
            ->assertJsonCount(2, 'items');
        $this->assertFalse($request->purchase()->exists());

        $this->post($url, [], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');

        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_WAREHOUSE, 'is_active' => true]));
        $this->post($url, ['file' => File::fake()->image('oc.png')], ['Accept' => 'application/json'])->assertForbidden();
    }
}
