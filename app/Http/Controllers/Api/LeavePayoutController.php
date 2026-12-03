<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use App\Services\LeavePayoutService;
use App\Services\PermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeavePayoutController extends Controller
{
    public function __construct(
        protected LeavePayoutService $payouts,
        protected PermissionService $permissions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->payouts->visibleTo($request->user())->map(fn (LeaveRequest $r) => $this->row($r))->values(),
            'can_mark' => $this->permissions->can($request->user(), 'leave_payouts', 'mark_paid'),
        ]);
    }

    public function markPaid(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $data = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:500']]);

        $updated = $this->payouts->markPaid($leaveRequest, $request->user(), $data['note'] ?? null);

        return response()->json(['data' => $this->row($updated)]);
    }

    /** Everything the register and its response-letter preview need. */
    protected function row(LeaveRequest $r): array
    {
        $employee = $r->employee;

        return [
            ...$r->only('id', 'ref', 'reference_number', 'employee_id', 'leave_type_id', 'days', 'approved_days', 'reason', 'letter_body', 'is_paid', 'status', 'payment_note'),
            'start_date' => $r->start_date?->toDateString(),
            'end_date' => $r->end_date?->toDateString(),
            'letter_issued_at' => $r->letter_issued_at?->toDateString(),
            'decided_at' => $r->decided_at?->toDateString(),
            'leave_type' => $r->leaveType?->name,
            'employee_name' => $employee?->full_name,
            'employee_title' => $employee?->position?->title,
            'department' => $employee?->department?->name,
            'zone' => $employee?->zone?->name,
            'paid_marked_at' => $r->paid_marked_at?->toIso8601String(),
            'paid_marked_by_name' => $r->paidMarker?->full_name,
            'assignments' => $r->assignments->map(fn ($a) => [
                'role' => $a->assigned_role_id,
                'assignee_id' => $a->assigned_employee_id,
                'assignee_name' => $a->assignee?->full_name,
                'status' => $a->status,
            ])->values(),
        ];
    }
}
