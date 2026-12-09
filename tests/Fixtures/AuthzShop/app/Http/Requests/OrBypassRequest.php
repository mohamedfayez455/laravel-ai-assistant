<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OrBypassRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('order')) || $this->input('bypass');
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
