<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OwnsItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->owns($this->route('order')->items);
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
