<?php

namespace App\Http\Requests;

use App\Models\LeaveReason;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $today = now()->toDateString();

        return [
            'leave_type_id' => ['required', Rule::exists('leave_types', 'id')],
            // The requester proposes the start date (tarehe ya kuanza); the
            // return date is decided by the approver at approval time.
            'start_date' => ['required', 'date', "after_or_equal:{$today}"],
            'end_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:start_date'],
            'is_half_day' => ['sometimes', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'request_body' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'is_emergency_exception' => ['sometimes', 'boolean'],
            'exception_reason' => ['required_if:is_emergency_exception,true', 'sometimes', 'nullable', 'string', 'max:500'],
            'leave_reason_id' => ['sometimes', 'nullable', 'integer'],
            // Set only when the employee will spend the leave outside the country.
            'destination_country' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }

    /**
     * A leave type that has active statutory reasons (Emergency, Leave Without
     * Pay, …) needs one chosen, and it must belong to that type.
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $typeId = $this->input('leave_type_id');
            if (! $typeId || $validator->errors()->has('leave_type_id')) {
                return;
            }

            $reasonId = $this->input('leave_reason_id');
            if ($reasonId !== null && $reasonId !== '') {
                $ok = LeaveReason::where('id', $reasonId)
                    ->where('leave_type_id', $typeId)
                    ->where('active', true)
                    ->exists();
                if (! $ok) {
                    $validator->errors()->add('leave_reason_id', 'Sababu iliyochaguliwa haihusiani na aina hii ya likizo (The selected reason does not belong to this leave type).');
                }

                return;
            }

            if (LeaveReason::where('leave_type_id', $typeId)->where('active', true)->exists()) {
                $validator->errors()->add('leave_reason_id', 'Chagua sababu ya likizo hii (Select the reason for this leave).');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'start_date.after_or_equal' => 'Likizo haiwezi kuanza tarehe iliyopita (Leave cannot start in the past).',
            'end_date.after_or_equal' => 'Tarehe ya kurudi haiwezi kuwa kabla ya tarehe ya kuanza likizo (Return date cannot be before the start date).',
            'exception_reason.required_if' => 'Sababu ya ubaguzi inahitajika kwa dharura/ubaguzi unaofuatiliwa (An exception reason is required for emergency exceptions).',
        ];
    }
}
