<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AbortUnlessRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless($this->user()->can('update', $this->route('order')), 403);

        return true;
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
