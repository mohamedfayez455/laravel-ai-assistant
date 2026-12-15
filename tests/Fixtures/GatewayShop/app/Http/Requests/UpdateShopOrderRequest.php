<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateShopOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'note' => 'nullable|string',
            'status' => 'nullable|string',
        ];
    }
}
