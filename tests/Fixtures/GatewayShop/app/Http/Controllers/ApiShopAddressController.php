<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Controllers;

use Fixtures\GatewayShop\Models\Address;

class ApiShopAddressController extends Controller
{
    // Soft delete behind a token guard: no session, so no password confirmation without a host resolver.
    public function destroy(Address $address)
    {
        $this->authorize('delete', $address);

        $address->delete();

        return response()->noContent();
    }
}
