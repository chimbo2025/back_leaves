<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Settlement of approved paid leave: Finance records that the employee has been
 * paid, and everyone concerned can see when that happened and who recorded it.
 */
class LeavePayoutService
{
    public function __construct(
        protected PermissionService $permissions,
        protected NotificationService $notifications,
        protected AuditService $audit,
        protected NakalaService $nakala,
    ) {}

    /** Approved paid leave the user is entitled to follow. */
    public function visibleTo(User $user): Collection
    {
        $viewer = $user->employee;
        if (! $viewer) {
            return collect();
        }

        $query = LeaveRequest::with(['employee.position', 'employee.department', 'employee.zone', 'leaveType', 'paidMarker', 'assignments.assignee'])
            ->where('status', 'approved')
            ->where('is_paid', true)
            ->orderByRaw('CASE WHEN paid_marked_at IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('decided_at');

        if ($this->permissions->can($user, 'leave_payouts', 'view_all')) {
            return $query->get();
        }

        return $query->get()->filter(fn (LeaveRequest $r) => $this->concerns($r, $viewer))->values();
    }

    public function markPaid(LeaveRequest $request, User $user, ?string $note = null): LeaveRequest
    {
        $actor = $user->employee;
        if (! $actor) {
            throw ValidationException::withMessages(['authorization' => 'Akaunti hii haina wasifu wa mtumishi.']);
        }
        if ($request->status !== 'approved' || ! $request->is_paid) {
            throw ValidationException::withMessages(['status' => 'Ni likizo iliyoidhinishwa na kulipwa pekee inayoweza kuwekwa alama ya malipo.']);
        }
        if ($request->employee_id === $actor->id) {
            throw ValidationException::withMessages(['authorization' => 'Huwezi kuthibitisha malipo yako mwenyewe (You cannot mark your own leave as paid).']);
        }

        DB::transaction(function () use ($request, $actor, $user, $note) {
            // Conditional update, so two accountants cannot both record it.
            $updated = LeaveRequest::whereKey($request->id)->whereNull('paid_marked_at')->update([
                'paid_marked_at' => now(),
                'paid_marked_by' => $actor->id,
                'payment_note' => $note,
            ]);
            if ($updated === 0) {
                throw ValidationException::withMessages(['status' => 'Malipo haya yameshawekwa alama (Already marked as paid).']);
            }
            $request->refresh();

            $this->audit->append('leave_request', (string) $request->id, 'mark_paid', $user->id, [
                'ref' => $request->ref,
                'paid_marked_at' => $request->paid_marked_at->toDateTimeString(),
                'paid_marked_by' => $actor->id,
                'paid_marked_by_name' => $actor->full_name,
                'note' => $note,
            ]);

            $when = $request->paid_marked_at->format('d/m/Y H:i');
            foreach ($this->followers($request)->reject(fn ($id) => $id === $actor->id) as $recipient) {
                $this->notifications->notify(
                    $recipient,
                    'leave_paid',
                    "{$request->ref} — malipo ya likizo ya {$request->employee?->full_name} yamethibitishwa na {$actor->full_name} tarehe {$when}.",
                    relatedEntityType: 'leave_request',
                    relatedEntityId: $request->id,
                );
            }
        });

        return $request->load('paidMarker');
    }

    /** Tell everyone who can settle payments that an approved paid leave is waiting. */
    public function notifyAccounting(LeaveRequest $request): void
    {
        // The DPP holds every code; the hand-off is for Finance.
        $ids = $this->holdersOf('leave_payouts.mark_paid', ['FINAL_AUTHORITY', PermissionService::BREAK_GLASS_ROLE]);

        foreach ($ids->reject(fn ($id) => $id === $request->employee_id) as $id) {
            $this->notifications->notify(
                $id,
                'payment_handoff',
                "{$request->ref} imeidhinishwa na italipwa. Thibitisha malipo ya mtumishi {$request->employee?->full_name} kwenye Malipo ya Likizo.",
                relatedEntityType: 'leave_request',
                relatedEntityId: $request->id,
            );
        }
    }

    /** Requester, approvers, HR, the DPP, the Deputy DPP and the NAKALA Directors. */
    protected function followers(LeaveRequest $request): Collection
    {
        return collect([$request->employee_id])
            ->merge($request->assignments()->where('status', '!=', 'skipped')->pluck('assigned_employee_id'))
            ->merge($this->holdersOf('leave_payouts.view_all'))
            ->merge(collect($this->nakala->recipients($request))->pluck('id'))
            ->filter()
            ->unique()
            ->values();
    }

    /** Employees holding a permission through a role that is in force today. */
    protected function holdersOf(string $code, array $exceptRoles = []): Collection
    {
        $today = now()->toDateString();

        return EmployeeRole::where('active', true)
            ->whereNotIn('role_id', $exceptRoles)
            ->whereHas('role', fn ($q) => $q->where('active', true)
                ->whereHas('permissions', fn ($p) => $p->where('code', $code)))
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->pluck('employee_id')
            ->unique()
            ->values();
    }

    /** Is this someone else's payment the viewer has a part in? */
    protected function concerns(LeaveRequest $request, Employee $viewer): bool
    {
        if ($request->employee_id === $viewer->id) {
            return true;
        }

        if ($request->assignments->contains(fn ($a) => $a->assigned_employee_id === $viewer->id && $a->status !== 'skipped')) {
            return true;
        }

        // A Director or zone Prosecutor who is copied on the letter. Only worth
        // resolving for someone in the same department or zone.
        $requester = $request->employee;
        $nearby = $requester && (
            ($viewer->zone_id && $viewer->zone_id === $requester->zone_id)
            || EmployeeRole::where('employee_id', $viewer->id)->where('department_id', $requester->department_id)->where('active', true)->exists()
        );

        return $nearby && collect($this->nakala->recipients($request))->contains('id', $viewer->id);
    }
}
