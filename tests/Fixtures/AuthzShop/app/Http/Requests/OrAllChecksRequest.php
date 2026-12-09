<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OrAllChecksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('order')) || $this->user()->hasPermissionTo('orders.update');
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
