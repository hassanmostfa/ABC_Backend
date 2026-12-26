<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class ReplyContactUsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422)
        );
    }

    public function rules(): array
    {
        return [
            'reply' => 'required|string|max:5000',
            'subject' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'reply.required' => 'The reply message is required.',
            'reply.string' => 'The reply message must be a string.',
            'reply.max' => 'The reply message may not be greater than 5000 characters.',
            'subject.string' => 'The subject must be a string.',
            'subject.max' => 'The subject may not be greater than 255 characters.',
        ];
    }
}
