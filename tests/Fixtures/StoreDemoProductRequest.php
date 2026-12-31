<?php

namespace Tests\Fixtures;

use App\Core\FormRequest;

class StoreDemoProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'     => 'required|string|min:3|max:50',
            'price'    => 'required|integer|between:100,1000000',
            'email'    => 'nullable|email',
            'role'     => 'sometimes|in:admin,editor,user',
            'password' => 'sometimes|min:6|confirmed',
        ];
    }
}
