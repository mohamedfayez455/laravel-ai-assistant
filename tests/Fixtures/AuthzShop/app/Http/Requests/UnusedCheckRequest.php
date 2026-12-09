<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UnusedCheckRequest extends FormRequest
{
    public function authorize(): bool
    {
        $this->user()->can('update', $this->route('order'));

        return true;
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
