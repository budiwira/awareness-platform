<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class StoreTtxPlaybookRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'title' => is_string($this->input('title')) ? trim($this->input('title')) : $this->input('title'),
            'description' => is_string($this->input('description')) ? trim($this->input('description')) : $this->input('description'),
            'content' => is_string($this->input('content')) ? trim($this->input('content')) : $this->input('content'),
        ]);
    }

    public function authorize(): bool
    {
        return $this->user()?->is_active === true
            && $this->user()->isTenantAdmin()
            && $this->user()->tenant_id !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'request_id' => ['required', 'uuid'],
            'title' => ['required', 'string', 'max:255', 'not_regex:/^\s*$/'],
            'description' => ['nullable', 'string', 'max:2000'],
            'content' => ['nullable', 'string', 'max:20000'],
            'tenant_id' => ['prohibited'],
            'is_active' => ['prohibited'],
            'structured_phases' => ['prohibited'],
        ];
    }
}
