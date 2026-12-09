<?php

declare(strict_types=1);

namespace Fixtures\InheritShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreOrderRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'sku' => 'required|string',
            'quantity' => 'required|integer',
        ];
    }
}
