<?php

declare(strict_types=1);

namespace Fixtures\WriteShop\Http\Controllers;

use Fixtures\WriteShop\Contracts\OrderRepository;
use Fixtures\WriteShop\Models\Order;
use Fixtures\WriteShop\Models\Role;
use Fixtures\WriteShop\Models\Token;
use Fixtures\WriteShop\Services\CancelService;
use Illuminate\Database\DatabaseManager;

class WriteController
{
    public function __construct(
        private OrderRepository $orders,
        private CancelService $service,
        private DatabaseManager $db,
    ) {}

    public function interfaceRepo(int $id)
    {
        $this->orders->delete($id);
    }

    public function serviceDepth(int $id)
    {
        $this->service->cancel($id);
    }

    public function foreachDelete()
    {
        foreach (Order::where('a', 1)->get() as $o) {
            $o->delete();
        }
    }

    public function eachDelete()
    {
        Order::all()->each(fn ($o) => $o->delete());
    }

    public function tapUpdate(Order $order)
    {
        tap($order)->update(['a' => 1]);
    }

    public function repoFindDelete(int $id)
    {
        $m = $this->orders->find($id);
        $m->delete();
    }

    public function vendorModelCreate()
    {
        Role::create(['name' => 'x']);
    }

    public function vendorModelDelete(Role $role)
    {
        $role->delete();
    }

    public function unjudgeableVendorDelete(Token $token)
    {
        $token->delete();
    }

    public function dbManagerDelete()
    {
        $this->db->table('x')->delete();
    }

    public function requestUserDelete()
    {
        request()->user()->delete();
    }

    public function destroyIds(array $ids)
    {
        Order::destroy($ids);
    }

    public function fillSave(Order $order)
    {
        $order->fill(['a' => 1])->save();
    }

    public function quietDelete(Order $order)
    {
        $order->deleteQuietly();
    }

    public function quietForceDelete(Order $order)
    {
        $order->forceDeleteQuietly();
    }

    public function failDelete(Order $order)
    {
        $order->deleteOrFail();
    }

    public function forceDestroyIds(array $ids)
    {
        Order::forceDestroy($ids);
    }

    public function truncateAll()
    {
        Order::truncate();
    }

    public function quietUpdate(Order $order)
    {
        $order->updateQuietly(['a' => 1]);
    }
}
