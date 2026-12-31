<?php

namespace App\Requests\Auth;

use App\Core\FormRequest;

class RefreshTokenRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'refresh_token' => 'required|string',
        ];
    }
}
