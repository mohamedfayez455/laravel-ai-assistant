<?php

declare(strict_types=1);

namespace Fixtures\AuthzShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NullsafeDenyRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_if($this->user()?->cannot('update', $this->route('order')), 403);

        return true;
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
