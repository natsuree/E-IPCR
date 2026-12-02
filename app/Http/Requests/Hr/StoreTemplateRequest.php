<?php

namespace App\Http\Requests\Hr;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTemplateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'period' => ['required', 'integer', 'exists:rating_periods,id'],
            // New templates only for the types that file IPCRs (teaching only in E-IPCR).
            'type' => ['required', Rule::in(\App\Enums\Role::filingTypes())],
            'copy_from' => ['nullable', 'integer', Rule::exists('ipcr_templates', 'id')->whereNull('deleted_at')],
        ];
    }
}
