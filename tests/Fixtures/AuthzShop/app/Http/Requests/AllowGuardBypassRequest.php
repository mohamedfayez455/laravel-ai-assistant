<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AllowGuardBypassRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->user()->can('update', $this->route('order'))) {
            return true;
        }

        return $this->input('bypass');
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
