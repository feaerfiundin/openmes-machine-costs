<?php

namespace Modules\MachineCosts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateMachineCostsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('Admin');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'auto_apply' => ['required', 'boolean'],
            'energy_tag' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9_]+$/'],
            'energy_price' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'rates' => ['present', 'array'],
            'rates.*.workstation_id' => ['required', 'integer', 'exists:workstations,id'],
            'rates.*.running_rate' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'rates.*.setup_rate' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'rates.*.maintenance_rate' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'energy_tag.regex' => __('The tag name may only contain letters, numbers and underscores.'),
        ];
    }
}
