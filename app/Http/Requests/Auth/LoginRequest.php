<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email'    => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'email.required' => 'Pengisian Email tidak sesuai.',
            'email.email'    => 'Pengisian Email tidak sesuai.',
            'email.string'   => 'Pengisian Email tidak sesuai.',
            'password.required' => 'Password yang diinputkan tidak sesuai.',
            'password.string'   => 'Password yang diinputkan tidak sesuai.',
        ];
    }
}
