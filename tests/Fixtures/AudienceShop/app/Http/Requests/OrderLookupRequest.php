<?php

declare(strict_types=1);

namespace Fixtures\AudienceShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OrderLookupRequest extends FormRequest
{
    public function rules(): array
    {
        return ['order_id' => 'required|integer'];
    }
}
