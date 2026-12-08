<?php

namespace App\Http\Requests\Api\V1\Profile;

use App\Support\PasswordRule;
use App\Http\Requests\Api\V1\ApiRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Validator;

class UpdatePasswordRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string'],
            'password' => ['different:current_password', ...PasswordRule::rules($this)],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! Hash::check((string) $this->input('current_password'), (string) $this->user()?->password)) {
                $validator->errors()->add('current_password', 'Le mot de passe actuel est incorrect.');
            }
        }];
    }
}
