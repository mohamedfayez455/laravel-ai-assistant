<?php

declare(strict_types=1);

namespace Fixtures\GatewayShop\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;

class AddNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', function (string $attribute, $value, \Closure $fail): void {
                if ($value === 'invalid') {
                    $fail('The note is invalid.');
                }
            }],
        ];
    }

    /**
     * A fixed top-level message: Laravel 8 says "The given data was invalid.", 9+ summarises the
     * first error. Pinning it keeps the committed examples identical on every supported version.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(new JsonResponse([
            'message' => (string) $validator->errors()->first(),
            'errors' => $validator->errors()->toArray(),
        ], 422));
    }
}
