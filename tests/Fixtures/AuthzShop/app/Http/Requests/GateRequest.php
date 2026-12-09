<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class GateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('update-order', $this->route('order'));
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
