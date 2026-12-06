<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDate;
use App\Models\User;
use App\Models\WorkflowAssignment;
use App\Models\Zone;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Blueprint Part 4 + frontend Reports view. All aggregates operate on
 * APPROVED request dates (leave_request_dates) so fractions/half-days and
 * overlapping requests are counted once. Nothing here auto-decides; tips are
 * advisory.
 *
 * ZONE SCOPING: every aggregate is constrained to the caller's zone/
 * department scope. Organisation-wide figures require reports.view_cross_zone
 * (HR, FINAL_AUTHORITY); everyone else sees only their own office, and a user
 * with no zone/department grant sees only their own records.
 */
class ReportService
{
    protected const APPROVED = 'approved';

    public function __construct(protected AccessScopeService $accessScope) {}

    /**
     * Apply report-level zone/department scoping to a query that already
     * joins (or is) the employees table under $alias.
     */
    protected function restrict(Builder $query, User $user, string $alias = 'employees'): Builder
    {
        $scope = $this->accessScope->forUser($user, AccessScopeService::REPORTS);

        if ($scope->canViewAllZones) {
            return $query;
        }

        if (! $scope->hasZoneScope()) {
            return $query->where("{$alias}.id", $user->employee?->id);
        }

        return $this->accessScope->applyEmployeeColumnScope($query, $alias, $scope->allowedZoneIds, $scope->allowedDepartmentIds);
    }

    /**
     * Optional page filters (zone, department, leave type) on a query that
     * joins employees and, when $withLeaveType is true, leave_requests.
     *
     * @param  array<string,mixed>  $filters
     */
    protected function narrow(Builder $query, array $filters, bool $withLeaveType = true): Builder
    {
        if (! empty($filters['zone_id'])) {
            $query->where('employees.zone_id', $filters['zone_id']);
        }

        if (! empty($filters['department_id'])) {
            $query->where('employees.department_id', $filters['department_id']);
        }

        if ($withLeaveType && ! empty($filters['leave_type_id'])) {
            $query->where('leave_requests.leave_type_id', $filters['leave_type_id']);
        }

        return $query;
    }

    /** Same contract for Eloquent LeaveRequest queries. */
    protected function restrictRequests(Builder $query, User $user): Builder
    {
        return $this->accessScope->applyLeaveRequestScope($query, $user, AccessScopeService::REPORTS);
    }

    public function usageByZone(string $from, string $to, User $user): array
    {
        return $this->usageGrouped('zone_id', $from, $to, $user);
    }

    protected function usageGrouped(string $column, string $from, string $to, User $user): array
    {
        $label = $column === 'zone_id' ? 'zone' : 'department';
        $table = $column === 'zone_id' ? 'zones' : 'departments';

        $query = LeaveRequestDate::query()
            ->join('leave_requests', 'leave_requests.id', '=', 'leave_request_dates.request_id')
            ->join('employees', 'employees.id', '=', 'leave_requests.employee_id')
            ->leftJoin($table, "{$table}.id", '=', "employees.{$column}")
            ->where('leave_requests.status', self::APPROVED)
            ->whereBetween('leave_request_dates.the_date', [$from, $to]);

        $this->restrict($query, $user);

        return $query->select(
            "employees.{$column}",
            DB::raw('SUM(leave_request_dates.day_fraction) as days'),
            DB::raw('COUNT(DISTINCT leave_requests.employee_id) as employees'),
            DB::raw('COUNT(DISTINCT leave_request_dates.request_id) as requests'),
        )
            ->groupBy("employees.{$column}")
            ->orderByDesc('days')
            ->get()
            ->map(fn ($r) => [
                $label.'_id' => $r->{$column},
                'name' => $r->{$column} ? $this->nameFor($table, $r->{$column}) : 'Unassigned',
                'days' => round((float) $r->days, 1),
                'employees' => (int) $r->employees,
                'requests' => (int) $r->requests,
            ])
            ->all();
    }

    protected function nameFor(string $table, ?string $id): string
    {
        if (! $id) {
            return 'Unassigned';
        }

        return ($table === 'zones' ? Zone::find($id) : Department::find($id))?->name ?? $id;
    }

    public function usageByDepartment(string $from, string $to, User $user): array
    {
        return $this->usageGrouped('department_id', $from, $to, $user);
    }

    public function usageByType(string $from, string $to, User $user): array
    {
        $query = LeaveRequestDate::query()
            ->join('leave_requests', 'leave_requests.id', '=', 'leave_request_dates.request_id')
            ->join('employees', 'employees.id', '=', 'leave_requests.employee_id')
            ->join('leave_types', 'leave_types.id', '=', 'leave_requests.leave_type_id')
            ->where('leave_requests.status', self::APPROVED)
            ->whereBetween('leave_request_dates.the_date', [$from, $to]);

        $this->restrict($query, $user);

        return $query->select('leave_types.code', 'leave_types.name', DB::raw('SUM(leave_request_dates.day_fraction) as days'), DB::raw('COUNT(DISTINCT leave_request_dates.request_id) as requests'))
            ->groupBy('leave_types.id', 'leave_types.code', 'leave_types.name')
            ->orderByDesc('days')
            ->get()
            ->map(fn ($r) => ['leave_type' => $r->code, 'name' => $r->name, 'days' => round((float) $r->days, 1), 'requests' => (int) $r->requests])
            ->all();
    }

    public function genderReport(string $from, string $to, User $user): array
    {
        $query = Employee::query()->where('is_active', true);

        $this->restrict($query, $user);

        return $query->withCount([
            'leaveRequests' => fn ($q) => $q->where('status', self::APPROVED)->where('start_date', '<=', $to)->where('end_date', '>=', $from),
        ])
            ->get()
            ->groupBy('gender')
            ->map(fn ($group, $gender) => [
                'gender' => $gender,
                'employees' => $group->count(),
                'requests' => $group->sum('leave_requests_count'),
            ])
            ->values()
            ->all();
    }

    /** Pending assignments grouped by role with over-SLA counts (display only). */
    public function bottleneck(?Carbon $asOf, User $user): array
    {
        $asOf = $asOf ?? now();

        $query = WorkflowAssignment::query()
            ->where('status', 'pending')
            ->join('leave_requests', 'leave_requests.id', '=', 'workflow_assignments.request_id')
            ->join('employees', 'employees.id', '=', 'leave_requests.employee_id')
            ->where('leave_requests.status', 'under_review');

        $this->restrict($query, $user);

        return $query->select(
            'workflow_assignments.assigned_role_id as role',
            DB::raw('COUNT(*) as pending'),
            DB::raw("SUM(CASE WHEN workflow_assignments.due_at < '{$asOf->toDateTimeString()}' THEN 1 ELSE 0 END) as overdue"),
        )
            ->groupBy('workflow_assignments.assigned_role_id')
            ->orderByDesc('pending')
            ->get()
            ->map(fn ($r) => [
            'role' => $r->role,
            'pending' => (int) $r->pending,
            'overdue' => (int) $r->overdue,
            'tip' => (int) $r->overdue > 0 ? "{$r->overdue} assignment(s) exceed SLA — reassign or chase." : null,
        ])
            ->all();
    }

    /** Approved leaves starting within the lookahead window, per employee. */
    public function upcoming(string $from, string $to, User $user): array
    {
        $query = LeaveRequest::query()
            ->where('status', self::APPROVED)
            ->whereBetween('start_date', [$from, $to]);

        $this->restrictRequests($query, $user);

        return $query->with(['employee', 'leaveType'])
            ->orderBy('start_date')
            ->get()
            ->map(fn (LeaveRequest $lr) => [
                'ref' => $lr->ref,
                'employee' => $lr->employee?->full_name,
                'department_id' => $lr->employee?->department_id,
                'zone_id' => $lr->employee?->zone_id,
                'leave_type' => $lr->leaveType?->code,
                'start_date' => $lr->start_date->toDateString(),
                'end_date' => $lr->end_date->toDateString(),
                'days' => (int) $lr->days,
            ])
            ->all();
    }

    /** Approved leave days per calendar month (from the exact date rows). */
    public function monthly(string $from, string $to, User $user, array $filters = []): array
    {
        $query = LeaveRequestDate::query()
            ->join('leave_requests', 'leave_requests.id', '=', 'leave_request_dates.request_id')
            ->join('employees', 'employees.id', '=', 'leave_requests.employee_id')
            ->where('leave_requests.status', self::APPROVED)
            ->whereBetween('leave_request_dates.the_date', [$from, $to]);

        $this->restrict($query, $user);
        $this->narrow($query, $filters);

        // DATE_FORMAT is MySQL-only; SQLite (test database) uses strftime.
        $monthExpr = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', leave_request_dates.the_date)"
            : "DATE_FORMAT(leave_request_dates.the_date, '%Y-%m')";

        return $query->select(DB::raw($monthExpr.' as month'), DB::raw('SUM(leave_request_dates.day_fraction) as days'), DB::raw('COUNT(DISTINCT leave_requests.employee_id) as employees'))
            ->groupBy('month')
            ->orderBy('month')
            ->get()
            ->map(fn ($r) => ['month' => $r->month, 'days' => round((float) $r->days, 1), 'employees' => (int) $r->employees])
            ->all();
    }

    /** Projected coverage (approved + under_review) per department per month. */
    public function forecast(string $from, string $to, User $user): array
    {
        $query = LeaveRequest::query()
            ->whereIn('status', [self::APPROVED, 'under_review'])
            ->where('start_date', '<=', $to)
            ->where('end_date', '>=', $from);

        $this->restrictRequests($query, $user);

        return $query->with('employee.department')
            ->get()
            ->groupBy(fn (LeaveRequest $lr) => $lr->employee?->department_id ?? 'unknown')
            ->map(function ($requests, $deptId) {
                $dept = Department::find($deptId);

                return [
                    'department' => $dept?->name ?? 'Unknown',
                    'requests' => $requests->count(),
                    'days' => (float) $requests->sum('days'),
                    'window' => [
                        'earliest' => $requests->min('start_date'),
                        'latest' => $requests->max('end_date'),
                    ],
                ];
            })
            ->values()
            ->all();
    }

    /** Absence calendar: which employees are away on each date in range. */
    public function staffingCoverage(string $from, string $to, User $user): array
    {
        $query = LeaveRequestDate::query()
            ->join('leave_requests', 'leave_requests.id', '=', 'leave_request_dates.request_id')
            ->join('employees', 'employees.id', '=', 'leave_requests.employee_id')
            ->where('leave_requests.status', self::APPROVED)
            ->whereBetween('leave_request_dates.the_date', [$from, $to]);

        $this->restrict($query, $user);

        return $query->select('the_date', 'employees.department_id', 'employees.full_name', 'leave_request_dates.day_fraction')
            ->orderBy('the_date')
            ->get()
            ->groupBy('the_date')
            ->map(function ($rows, $date) {
                $byDept = $rows->groupBy('department_id')->map(fn ($d) => $d->count())->sortDesc();

                return [
                    'date' => $date,
                    'absent_total' => $rows->count(),
                    'per_department' => $byDept->map(fn ($n, $d) => ['department_id' => $d, 'absent' => $n])->values(),
                    'tip' => $rows->count() >= 5 ? "Heavy absence on {$date} — check staffing." : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Open approval steps per approver. The queue counts every pending step on
     * a request still in the approval chain, and "overdue" means the step's
     * due date has passed.
     */
    public function approverQueue(User $user, array $filters = []): array
    {
        $query = WorkflowAssignment::query()
            ->where('workflow_assignments.status', 'pending')
            ->join('leave_requests', 'leave_requests.id', '=', 'workflow_assignments.request_id')
            ->join('employees', 'employees.id', '=', 'leave_requests.employee_id')
            ->join('employees as approvers', 'approvers.id', '=', 'workflow_assignments.assigned_employee_id')
            ->leftJoin('positions', 'positions.id', '=', 'approvers.position_id')
            ->whereIn('leave_requests.status', ['submitted', 'under_review']);

        $this->restrict($query, $user);
        $this->narrow($query, $filters);

        $now = now()->toDateTimeString();

        return $query->select(
            'workflow_assignments.assigned_employee_id as employee_id',
            'approvers.full_name as name',
            'positions.title as title',
            DB::raw('COUNT(*) as pending'),
            DB::raw("SUM(CASE WHEN workflow_assignments.due_at IS NOT NULL AND workflow_assignments.due_at < '{$now}' THEN 1 ELSE 0 END) as overdue"),
        )
            ->groupBy('workflow_assignments.assigned_employee_id', 'approvers.full_name', 'positions.title')
            ->orderByDesc('overdue')
            ->orderByDesc('pending')
            ->get()
            ->map(fn ($r) => [
                'employee_id' => $r->employee_id,
                'name' => $r->name,
                'title' => $r->title,
                'pending' => (int) $r->pending,
                'overdue' => (int) $r->overdue,
            ])
            ->all();
    }

    /**
     * Staff out per day for every office in the caller's scope, from the exact
     * approved leave dates. Headcount is the active staff the caller may see,
     * so the denominator and the absences always come from the same scope.
     */
    public function zoneCoverage(string $from, string $to, User $user, array $filters = []): array
    {
        $staffQuery = Employee::query()->where('is_active', true);
        $this->restrict($staffQuery, $user);
        $this->narrow($staffQuery, $filters, false);
        $staff = $staffQuery->select('zone_id', DB::raw('COUNT(*) as total'))->groupBy('zone_id')->pluck('total', 'zone_id');

        $absentQuery = LeaveRequestDate::query()
            ->join('leave_requests', 'leave_requests.id', '=', 'leave_request_dates.request_id')
            ->join('employees', 'employees.id', '=', 'leave_requests.employee_id')
            ->where('leave_requests.status', self::APPROVED)
            ->whereBetween('leave_request_dates.the_date', [$from, $to]);
        $this->restrict($absentQuery, $user);
        $this->narrow($absentQuery, $filters);

        $absent = $absentQuery
            ->select('employees.zone_id', 'leave_request_dates.the_date', DB::raw('COUNT(DISTINCT leave_requests.employee_id) as absent'))
            ->groupBy('employees.zone_id', 'leave_request_dates.the_date')
            ->get()
            ->groupBy('zone_id');

        $zones = Zone::query()->get(['id', 'name', 'short'])->keyBy('id');

        return $staff->keys()
            ->filter(fn ($zoneId) => $zoneId !== null)
            ->map(fn ($zoneId) => [
                'zone_id' => $zoneId,
                'zone' => $zones->get($zoneId)?->short ?? $zones->get($zoneId)?->name ?? $zoneId,
                'staff' => (int) $staff->get($zoneId),
                'days' => collect($absent->get($zoneId, []))
                    ->map(fn ($r) => ['date' => substr((string) $r->the_date, 0, 10), 'absent' => (int) $r->absent])
                    ->sortBy('date')
                    ->values()
                    ->all(),
            ])
            ->sortBy('zone')
            ->values()
            ->all();
    }
}
