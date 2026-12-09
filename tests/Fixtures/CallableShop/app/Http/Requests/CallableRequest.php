<?php

declare(strict_types=1);

namespace Fixtures\CallableShop\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CallableRequest extends FormRequest
{
    public function authorize(): bool
    {
        $names = array_map(strtolower(...), ['A']);

        abort_unless($this->user()->can(...$names), 403);

        return $this->user()->id === $this->route('order')->user_id;
    }

    public function rules(): array
    {
        return ['status' => 'required|string'];
    }
}
