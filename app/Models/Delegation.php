<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Delegation extends Model
{
    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id', 'delegator_employee_id', 'delegate_employee_id', 'role_id', 'approval_role_id',
        'scope_department_id', 'scope_division_id', 'scope_unit_id', 'scope_zone_id',
        'start_date', 'end_date', 'authorized_by', 'requested_by', 'reviewed_by',
        'reviewed_at', 'review_note', 'active', 'status',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'reviewed_at' => 'datetime',
        'active' => 'boolean',
    ];

    /** Only an approved, non-revoked delegation may route work. */
    public function isEffective(): bool
    {
        return $this->active && ($this->status ?? 'approved') === 'approved';
    }

    /** The delegation window contains the given day (defaults to today). */
    public function coversDate(?string $date = null): bool
    {
        $day = $date ? \Carbon\Carbon::parse($date) : \Carbon\Carbon::today();

        return \Carbon\Carbon::parse($this->start_date)->lte($day)
            && \Carbon\Carbon::parse($this->end_date)->gte($day);
    }

    /**
     * Does this delegation's organisation scope cover the requester's
     * placement? A NULL scope column means "no restriction at that level".
     */
    public function coversEmployee(Employee $employee): bool
    {
        if ($this->scope_zone_id && $employee->zone_id && $this->scope_zone_id !== $employee->zone_id) {
            return false;
        }
        if ($this->scope_department_id && $employee->department_id && $this->scope_department_id !== $employee->department_id) {
            return false;
        }
        if ($this->scope_division_id && $employee->division_id && $this->scope_division_id !== $employee->division_id) {
            return false;
        }
        if ($this->scope_unit_id && $employee->unit_id && $this->scope_unit_id !== $employee->unit_id) {
            return false;
        }

        return true;
    }

    public function delegator(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'delegator_employee_id');
    }

    public function delegate(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'delegate_employee_id');
    }

    public function approvalRole(): BelongsTo
    {
        return $this->belongsTo(ApprovalRole::class, 'approval_role_id');
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }
}