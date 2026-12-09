<?php

declare(strict_types=1);

namespace Fixtures\TestMatching\Tests\Feature;

use Fixtures\TestMatching\Http\Controllers\InvoiceController;
use Fixtures\TestMatching\Http\Controllers\ReportController;

final class OrderTest
{
    public function test_store_by_route_name(): void
    {
        $this->post(route('orders.store'), ['sku' => 'a'])->assertCreated();
    }

    public function test_cancel_by_uri_with_dynamic_id(): void
    {
        $order = $this->makeOrder();
        $this->postJson('/api/orders/'.$order->id.'/cancel')->assertOk();
    }

    public function test_invoice_wrong_verb(): void
    {
        // GET on a URI that is only registered for PUT.
        $this->get('/api/invoices/7')->assertStatus(405);
        $this->assertInstanceOf(InvoiceController::class, null);
    }

    public function test_report_via_action(): void
    {
        $this->get(action([ReportController::class, 'export']))->assertOk();
    }
}
