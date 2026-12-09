<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class GateAuthorizeRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('update-order', $this->route('order'));

        return true;
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
