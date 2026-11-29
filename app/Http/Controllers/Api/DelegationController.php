<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDelegationRequest;
use App\Models\ApprovalRole;
use App\Models\Delegation;
use App\Models\Employee;
use App\Services\PermissionService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DelegationController extends Controller
{
    protected NotificationService $notifications;

    public function __construct(NotificationService $notifications)
    {
        $this->notifications = $notifications;
    }
    /**
     * The delegation form still speaks legacy role codes, while the resolver
     * targets the dynamic approval-role catalog. Keep the bridge in one place
     * so a stored delegation is visible to WorkflowResolver immediately.
     *
     * @var array<string,string>
     */
    private const APPROVAL_ROLE_MAP = [
        'SUPERVISOR' => 'supervisor',
        'DEPT_HEAD' => 'department_head',
        'ZONAL_HEAD' => 'zonal_head',
        'UNIT_HEAD' => 'unit_head',
        'DIVISION_HEAD' => 'division_head',
        'HR' => 'hr_reviewer',
        'HR_RECORDER' => 'hr_recorder',
        'DEPUTY_DPP' => 'deputy_dpp',
        'FINAL_AUTHORITY' => 'final_authority',
        'ACCOUNTING' => 'accounting_reviewer',
    ];

    /**
     * Can the signed-in user review (approve/reject) delegation requests?
     * Final authority always can; otherwise the delegations.update permission
     * (HR / deputy DPP) is required.
     */
    private function canReview(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }

        if (app(PermissionService::class)->can($user, 'delegations', 'update')) {
            return true;
        }

        $employee = $user->employee;
        if (! $employee) {
            return false;
        }

        return $employee->roles()
            ->where(function ($q) {
                $q->where('roles.is_final_authority', true)
                    ->orWhere('roles.id', 'FINAL_AUTHORITY')
                    ->orWhere('roles.id', 'DEPUTY_DPP');
            })
            ->exists();
    }

    /** The delegator must actively hold the role they are handing over. */
    private function holdsRole(Employee $delegator, string $roleId): bool
    {
        return $delegator->roles()
            ->where('roles.id', $roleId)
            ->where(function ($q) {
                $q->whereNull('employee_roles.effective_from')
                    ->orWhereDate('employee_roles.effective_from', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('employee_roles.effective_to')
                    ->orWhereDate('employee_roles.effective_to', '>=', now());
            })
            ->where(function ($q) {
                $q->where('roles.active', true)->orWhereNull('roles.active');
            })
            ->exists();
    }

    /** Map a role id to a catalog approval-role id when one exists. */
    private function approvalRoleIdFor(string $roleId): ?string
    {
        $mapped = self::APPROVAL_ROLE_MAP[$roleId] ?? $roleId;

        return ApprovalRole::where('id', $mapped)
            ->orWhere('code', $mapped)
            ->value('id');
    }

    private function nextId(): string
    {
        $n = Delegation::count() + 1;
        do {
            $id = 'del'.$n;
            $n++;
        } while (Delegation::whereKey($id)->exists());

        return $id;
    }

    /**
     * Reviewers (final authority / delegated approvers) see every delegation,
     * pending requests first. Everyone else sees the delegations they granted,
     * received or requested.
     */
    public function index(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;
        if (! $employee) {
            return response()->json(['data' => []]);
        }

        $query = Delegation::with(['delegator', 'delegate', 'role', 'approvalRole'])
            ->orderByDesc('created_at');

        if ($this->canReview($request)) {
            $query->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END");
        } else {
            $query->where(function ($q) use ($employee) {
                $q->where('delegator_employee_id', $employee->id)
                    ->orWhere('delegate_employee_id', $employee->id)
                    ->orWhere('requested_by', $employee->id);
            });
        }

        return response()->json(['data' => $query->get()]);
    }

    /**
     * A reviewer creates an approved delegation directly. Anyone else creates
     * a request that waits for final authority approval before it routes work.
     */
    public function store(StoreDelegationRequest $request): JsonResponse
    {
        $actor = $request->user()->employee;
        if (! $actor) {
            return response()->json(['message' => 'No employee profile is linked to this account.'], 422);
        }

        $isReviewer = $this->canReview($request);
        $delegatorId = $request->input('delegator_employee_id') ?: $actor->id;
        $delegator = Employee::find($delegatorId);

        if (! $delegator || ! $delegator->is_active) {
            throw ValidationException::withMessages([
                'delegator_employee_id' => 'The delegator is missing or inactive.',
            ]);
        }

        if (! $isReviewer && $delegator->id !== $actor->id) {
            return response()->json([
                'message' => 'You can only create a delegation for yourself unless you are final authority.',
            ], 403);
        }

        if ($delegator->id === $request->delegate_employee_id) {
            throw ValidationException::withMessages([
                'delegate_employee_id' => 'You cannot delegate to yourself.',
            ]);
        }

        $delegate = Employee::find($request->delegate_employee_id);
        if (! $delegate || ! $delegate->is_active) {
            throw ValidationException::withMessages([
                'delegate_employee_id' => 'The selected delegate is missing or inactive.',
            ]);
        }

        if (! $this->holdsRole($delegator, $request->role_id)) {
            throw ValidationException::withMessages([
                'role_id' => 'The delegator does not currently hold this role.',
            ]);
        }

        // Prevent overlapping live requests for the same delegator + role.
        $overlap = Delegation::where('delegator_employee_id', $delegator->id)
            ->where('role_id', $request->role_id)
            ->whereIn('status', ['pending', 'approved'])
            ->where(function ($q) {
                $q->where('status', 'pending')->orWhere('active', true);
            })
            ->whereDate('start_date', '<=', $request->end_date)
            ->whereDate('end_date', '>=', $request->start_date)
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages([
                'role_id' => 'A delegation for this role already overlaps the requested period. Revoke or replace it first.',
            ]);
        }

        $approved = $isReviewer;

        $delegation = Delegation::create([
            'id' => $this->nextId(),
            'delegator_employee_id' => $delegator->id,
            'delegate_employee_id' => $delegate->id,
            'role_id' => $request->role_id,
            'approval_role_id' => $this->approvalRoleIdFor($request->role_id),
            'scope_department_id' => $request->input('scope_department_id'),
            'scope_division_id' => $request->input('scope_division_id'),
            'scope_unit_id' => $request->input('scope_unit_id'),
            'scope_zone_id' => $request->input('scope_zone_id'),
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'authorized_by' => $approved ? $actor->id : null,
            'requested_by' => $actor->id,
            'reviewed_by' => $approved ? $actor->id : null,
            'reviewed_at' => $approved ? now() : null,
            'review_note' => $request->input('review_note'),
            'active' => $approved,
            'status' => $approved ? 'approved' : 'pending',
        ]);

        // Notify final authority when a delegation request is submitted for approval.
        if (! $approved) {
            $finalAuthorities = Employee::whereHas('roles', function ($q) {
                $q->whereIn('roles.id', ['FINAL_AUTHORITY', 'DEPUTY_DPP']);
            })->where('is_active', true)->get();
            foreach ($finalAuthorities as $fa) {
                $this->notifications->notify(
                    $fa->id,
                    'delegation_request',
                    "Ombi jipya la uwakilishi: {$delegator->full_name} anamtaka {$delegate->full_name} kwa mamlaka ya {$request->role_id}. / New delegation request: {$delegator->full_name} wants to delegate {$request->role_id} authority to {$delegate->full_name}.",
                    'in_system',
                    'delegation',
                    $delegation->id,
                );
            }
        }

        return response()->json(['data' => $delegation->load(['delegator', 'delegate', 'role', 'approvalRole'])], 201);
    }

    /**
     * Final authority approves a pending request. The reviewer may also change
     * the selected delegate, the period or the organisation scope before
     * accepting (the "handover" the employee proposed).
     */
    public function approve(Request $request, Delegation $delegation): JsonResponse
    {
        if (! $this->canReview($request)) {
            return response()->json(['message' => 'Only final authority can approve delegation requests.'], 403);
        }

        $actor = $request->user()->employee;

        $data = $request->validate([
            'delegate_employee_id' => ['nullable', Rule::exists('employees', 'id')],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'scope_department_id' => ['nullable', Rule::exists('departments', 'id')],
            'scope_division_id' => ['nullable', Rule::exists('departments', 'id')],
            'scope_unit_id' => ['nullable', Rule::exists('departments', 'id')],
            'scope_zone_id' => ['nullable', Rule::exists('zones', 'id')],
            'review_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $delegateId = $data['delegate_employee_id'] ?? $delegation->delegate_employee_id;
        if ($delegateId === $delegation->delegator_employee_id) {
            throw ValidationException::withMessages([
                'delegate_employee_id' => 'You cannot delegate to the delegator themselves.',
            ]);
        }

        $start = $data['start_date'] ?? $delegation->start_date?->toDateString();
        $end = $data['end_date'] ?? $delegation->end_date?->toDateString();
        if ($start && $end && $end < $start) {
            throw ValidationException::withMessages([
                'end_date' => 'The end date must be on or after the start date.',
            ]);
        }

        $delegation->update([
            'delegate_employee_id' => $delegateId,
            'start_date' => $start,
            'end_date' => $end,
            'scope_department_id' => $request->has('scope_department_id') ? $request->input('scope_department_id') : $delegation->scope_department_id,
            'scope_division_id' => $request->has('scope_division_id') ? $request->input('scope_division_id') : $delegation->scope_division_id,
            'scope_unit_id' => $request->has('scope_unit_id') ? $request->input('scope_unit_id') : $delegation->scope_unit_id,
            'scope_zone_id' => $request->has('scope_zone_id') ? $request->input('scope_zone_id') : $delegation->scope_zone_id,
            'authorized_by' => $actor?->id,
            'reviewed_by' => $actor?->id,
            'reviewed_at' => now(),
            'review_note' => $request->input('review_note') ?? $delegation->review_note,
            'active' => true,
            'status' => 'approved',
        ]);

        $delegate = Employee::find($delegateId);
        $delegator = Employee::find($delegation->delegator_employee_id);
        $startStr = $start ?? $delegation->start_date?->toDateString();
        $endStr = $end ?? $delegation->end_date?->toDateString();

        if ($delegator) {
            $this->notifications->notify(
                $delegator->id,
                'delegation_approved',
                "Uwakilishi wako umeidhinishwa: " . ($delegate?->full_name ?? $delegateId) . " atachukua mamlaka ya {$delegation->role_id} kuanzia {$startStr} hadi {$endStr}. / Your delegation request has been approved: " . ($delegate?->full_name ?? $delegateId) . " will hold {$delegation->role_id} authority from {$startStr} to {$endStr}.",
                'in_system',
                'delegation',
                $delegation->id,
            );
        }
        if ($delegate) {
            $this->notifications->notify(
                $delegate->id,
                'delegation_approved',
                "Umepewa mamlaka ya {$delegation->role_id} kutoka kwa " . ($delegator?->full_name ?? $delegation->delegator_employee_id) . " kuanzia {$startStr} hadi {$endStr}. / You have been granted {$delegation->role_id} authority from " . ($delegator?->full_name ?? $delegation->delegator_employee_id) . " from {$startStr} to {$endStr}.",
                'in_system',
                'delegation',
                $delegation->id,
            );
        }

        return response()->json(['data' => $delegation->fresh(['delegator', 'delegate', 'role', 'approvalRole'])]);
    }

    /** Final authority rejects a pending request; no authority is routed. */
    public function reject(Request $request, Delegation $delegation): JsonResponse
    {
        if (! $this->canReview($request)) {
            return response()->json(['message' => 'Only final authority can reject delegation requests.'], 403);
        }

        $data = $request->validate([
            'review_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $delegation->update([
            'active' => false,
            'status' => 'rejected',
            'reviewed_by' => $request->user()->employee?->id,
            'reviewed_at' => now(),
            'review_note' => $data['review_note'] ?? null,
        ]);

        if ($delegation->delegator_employee_id) {
            $this->notifications->notify(
                $delegation->delegator_employee_id,
                'delegation_rejected',
                "Ombi lako la uwakilishi limekataliwa. / Your delegation request has been rejected.",
                'in_system',
                'delegation',
                $delegation->id,
            );
        }

        return response()->json(['data' => $delegation->fresh(['delegator', 'delegate', 'role', 'approvalRole'])]);
    }

    public function revoke(Request $request, Delegation $delegation): JsonResponse
    {
        $actor = $request->user()->employee;
        $isOwner = $actor && $delegation->delegator_employee_id === $actor->id;
        $isRequester = $actor && $delegation->requested_by === $actor->id;

        if (! $isOwner && ! $isRequester && ! $this->canReview($request)) {
            return response()->json(['message' => 'You can only revoke your own delegation.'], 403);
        }

        $delegation->update([
            'active' => false,
            'status' => $delegation->status === 'pending' ? 'rejected' : $delegation->status,
        ]);

        return response()->json(['data' => $delegation->fresh(['delegator', 'delegate', 'role', 'approvalRole'])]);
    }
}
