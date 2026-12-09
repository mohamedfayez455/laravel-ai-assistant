<?php

declare(strict_types=1);

namespace Fixtures\InheritShop\Http\Controllers;

use Fixtures\InheritShop\Concerns\ArchivesOrders;
use Fixtures\InheritShop\Http\Requests\StoreOrderRequest;
use Fixtures\InheritShop\Models\Order;
use Fixtures\InheritShop\Services\AuditService;
use Fixtures\InheritShop\Services\InvoiceService;
use Fixtures\InheritShop\Services\LedgerService;
use Fixtures\InheritShop\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

class OrderController extends CrudController
{
    use ArchivesOrders;

    // destroy() is inherited from CrudController.

    public function update(Request $request, Order $order)
    {
        return parent::update($request, $order);
    }

    public function store(StoreOrderRequest $request, OrderService $svc)
    {
        $svc->create($request->validated());
    }

    public function invoice(Request $request)
    {
        app(InvoiceService::class)->issue($request->all());
    }

    public function audit(Request $request)
    {
        App::make(AuditService::class)->record($request->all());
    }

    public function ledger(Request $request)
    {
        resolve(LedgerService::class)->post($request->all());
    }

    public function refund(Order $order)
    {
        $this->doRefund($order);
    }

    protected function doRefund(Order $order): void
    {
        $this->authorize('refund', $order);

        $order->update(['refunded' => true]);
    }
}
