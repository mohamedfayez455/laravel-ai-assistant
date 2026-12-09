<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AllowGuardRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->user()->can('update', $this->route('order'))) {
            return true;
        }

        return false;
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
