<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PermissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermissionTo('orders.update');
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
