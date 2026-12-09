<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class IndexOrdersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'status' => 'nullable|string',
            'page' => 'nullable|integer',
            'user_id' => 'nullable|integer',
            'filters' => 'nullable|array',
            'filters.*' => 'string',
            'since' => 'nullable|date',
        ];
    }
}
