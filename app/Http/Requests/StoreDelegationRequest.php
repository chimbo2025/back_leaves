<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDelegationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // A reviewer may create a delegation on behalf of another holder.
            'delegator_employee_id' => ['nullable', Rule::exists('employees', 'id')],
            'delegate_employee_id' => ['required', Rule::exists('employees', 'id')],
            'role_id' => ['required', Rule::exists('roles', 'id')],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            // Exact organisation scope of the delegated authority.
            'scope_department_id' => ['nullable', Rule::exists('departments', 'id')],
            'scope_division_id' => ['nullable', Rule::exists('departments', 'id')],
            'scope_unit_id' => ['nullable', Rule::exists('departments', 'id')],
            'scope_zone_id' => ['nullable', Rule::exists('zones', 'id')],
            'review_note' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
