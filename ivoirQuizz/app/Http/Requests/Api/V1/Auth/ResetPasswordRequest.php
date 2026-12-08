<?php

namespace App\Http\Requests\Api\V1\Auth;

use App\Support\PasswordRule;
use App\Http\Requests\Api\V1\ApiRequest;

class ResetPasswordRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email:rfc', 'max:191'],
            'token' => ['required', 'string'],
            'password' => PasswordRule::rules($this),
        ];
    }
}
