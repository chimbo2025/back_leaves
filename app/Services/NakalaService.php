<?php

namespace App\Services;

use App\Models\ApprovalRole;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeApprovalRole;
use App\Models\EmployeeRole;
use App\Models\LeaveRequest;
use App\Models\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * NAKALA — the "copy to" list printed at the foot of the official response
 * letter.
 *
 * It starts from the approval workflow that handled the request, but not every
 * approver is a copy recipient and some recipients (the Deputy DPP) never sit
 * in a workflow:
 *
 *   requester is a Director      → Deputy DPP, then the DPP
 *   requester works in a zone    → the zone's Prosecutor (Mwendesha Mashtaka) in charge
 *   requester works in HQ        → the Director heading their department
 *                                  (taken from the approval chain), then Deputy DPP
 *
 * The requester is never listed on their own letter. The accounting officer is
 * appended by the letter itself when the leave is paid.
 */
class NakalaService
{
    /**
     * Role ids, covering both the seeded catalog and the custom roles created
     * from the admin console (ROLE_ prefix).
     */
    private const DEPUTY_DPP_ROLES = ['DEPUTY_DPP', 'ROLE_DEPUTY_DPP'];

    private const DIRECTOR_ROLES = ['DEPT_HEAD', 'ROLE_INTERNAL_DIRECTOR'];

    private const DIRECTOR_APPROVAL_ROLES = ['department_head', 'internal_director', 'role_internal_director'];

    /**
     * @return array<int, array{id: string, name: string, position: ?string, role: string}>
     */
    public function recipients(LeaveRequest $request): array
    {
        $employee = $request->employee?->loadMissing(['position', 'zone']);
        if (! $employee) {
            return [];
        }

        $request->loadMissing('assignments.step.approvalRole');

        $deputy = fn () => $this->holders(self::DEPUTY_DPP_ROLES, ['deputy_dpp', 'role_deputy_dpp'], 'Deputy DPP', ['deputy director of public prosecutions', 'naibu mkurugenzi wa mashtaka']);
        $others = fn (Collection $rows) => $rows
            ->filter(fn (array $row) => $row['id'] !== $employee->id)
            ->unique('id')
            ->values();

        if ($this->isDirector($employee)) {
            $list = $deputy()->concat($this->holders(['FINAL_AUTHORITY'], ['final_authority'], 'DPP'));
        } elseif ($employee->zone && ! $employee->zone->is_hq) {
            $list = $others($this->zoneProsecutors($request, $employee));
            // The zone's Prosecutor asking for their own leave, or a zone with
            // nobody appointed: never print an empty copy list.
            if ($list->isEmpty()) {
                $list = $deputy();
            }
        } else {
            $list = $this->directors($request, $employee)->concat($deputy());
        }

        return $others($list)->all();
    }

    /** A Director: heads a department, or holds a Director role or position. */
    protected function isDirector(Employee $employee): bool
    {
        $holdsHeadRole = EmployeeRole::where('employee_id', $employee->id)
            ->whereIn('role_id', self::DIRECTOR_ROLES)
            ->where('active', true)
            ->exists()
            || EmployeeApprovalRole::where('employee_id', $employee->id)
                ->whereIn('approval_role_id', self::DIRECTOR_APPROVAL_ROLES)
                ->exists();

        if ($holdsHeadRole) {
            return true;
        }

        $title = mb_strtolower((string) $employee->position?->title);

        // "Mkurugenzi"/"Director …" but not the DPP himself or his deputy.
        return (str_contains($title, 'mkurugenzi') || str_starts_with($title, 'director'))
            && ! str_contains($title, 'prosecution')
            && ! str_contains($title, 'mashtaka');
    }

    /** The Director(s) in the request's approval chain, else the department head on record. */
    protected function directors(LeaveRequest $request, Employee $employee): Collection
    {
        $stepRoles = [...self::DIRECTOR_APPROVAL_ROLES, 'dept_head', 'division_head', 'unit_head'];

        $fromChain = $request->assignments
            ->filter(fn ($a) => $a->assigned_employee_id !== null
                && (in_array(strtolower((string) $a->assigned_role_id), $stepRoles, true)
                    || in_array(strtolower((string) $a->step?->approvalRole?->code), $stepRoles, true)))
            ->map(fn ($a) => $a->assignee)
            ->filter();

        if ($fromChain->isNotEmpty()) {
            return $fromChain->map(fn (Employee $e) => $this->row($e, 'Director'))->unique('id')->values();
        }

        // Not in a workflow step (e.g. no department on the staff record):
        // fall back to whoever is head of the requester's unit/division/department.
        $units = collect([$employee->unit_id, $employee->division_id, $employee->department_id])->filter();
        $chain = collect();
        foreach ($units as $id) {
            $dept = Department::find($id);
            while ($dept && ! $chain->contains($dept->id)) {
                $chain->push($dept->id);
                $dept = $dept->parent;
            }
        }

        $ids = EmployeeRole::whereIn('department_id', $chain->all())
            ->whereIn('role_id', self::DIRECTOR_ROLES)
            ->where('active', true)
            ->pluck('employee_id');

        return Employee::with('position')->whereIn('id', $ids)->where('is_active', true)->get()
            ->map(fn (Employee $e) => $this->row($e, 'Director'));
    }

    /**
     * The Prosecutor in charge of the requester's zone. Many staff may hold the
     * Prosecutor role, so the whole list is never printed: the Prosecutor who
     * heads the zone, else the Prosecutor(s) who handled this request, else the
     * only Prosecutor in the zone, else the zone head.
     */
    protected function zoneProsecutors(LeaveRequest $request, Employee $employee): Collection
    {
        if (! $employee->zone_id) {
            return collect();
        }

        $zoneId = $employee->zone_id;
        // Scoped to this zone, or unscoped and held by someone posted there.
        $inZone = fn (string $column) => fn ($q) => $q->where($column, $zoneId)
            ->orWhere(fn ($w) => $w->whereNull($column)
                ->whereIn('employee_id', Employee::where('zone_id', $zoneId)->select('id')));

        $prosecutorIds = $this->activeGrants(
            EmployeeRole::whereIn('role_id', $this->prosecutorRoleIds(Role::query()))
                ->where('active', true)
                ->where($inZone('scope_zone_id'))
        )
            ->merge($this->activeGrants(
                EmployeeApprovalRole::whereIn('approval_role_id', $this->prosecutorRoleIds(ApprovalRole::query()))
                    ->where($inZone('zone_id'))
            ))
            ->unique()
            ->reject(fn ($id) => $id === $employee->id);

        $headIds = $this->activeGrants(
            EmployeeRole::where('role_id', 'ZONAL_HEAD')->where('scope_zone_id', $zoneId)->where('active', true)
        )
            ->merge($this->activeGrants(
                EmployeeApprovalRole::where('approval_role_id', 'zonal_head')->where('zone_id', $zoneId)
            ))
            ->unique();

        $picked = $prosecutorIds->intersect($headIds);
        if ($picked->isEmpty()) {
            $picked = $prosecutorIds->intersect($request->assignments->pluck('assigned_employee_id')->filter());
        }
        if ($picked->isEmpty() && $prosecutorIds->count() === 1) {
            $picked = $prosecutorIds;
        }
        if ($picked->isEmpty()) {
            $picked = $headIds;
        }

        return Employee::with('position')->whereIn('id', $picked->values()->all())->where('is_active', true)->get()
            ->map(fn (Employee $e) => $this->row($e, 'Prosecutor'));
    }

    /**
     * Ids of the roles called "Prosecutor" / "Mwendesha Mashtaka". The role is
     * created by an administrator, so it is matched by name rather than one id.
     *
     * @return array<int, string>
     */
    protected function prosecutorRoleIds(Builder $query): array
    {
        return $query->where(function ($q) {
            foreach (['%prosecutor%', '%mwendesha%'] as $needle) {
                $q->orWhereRaw('LOWER(name) LIKE ?', [$needle])->orWhereRaw('LOWER(id) LIKE ?', [$needle]);
            }
        })->pluck('id')->all();
    }

    /** Employee ids of the grants in this query that are in force today. */
    protected function activeGrants(Builder $query): Collection
    {
        $today = now()->toDateString();

        return collect($query
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->pluck('employee_id')
            ->all());
    }

    /** Active holders of a role, via employee_roles or employee_approval_roles. */
    protected function holders(array $roleIds, array $approvalRoleIds, string $label, array $titleFallback = []): Collection
    {
        $ids = $this->activeGrants(EmployeeRole::whereIn('role_id', $roleIds)->where('active', true))
            ->merge($this->activeGrants(EmployeeApprovalRole::whereIn('approval_role_id', $approvalRoleIds)));

        $found = Employee::with('position')->whereIn('id', $ids->unique()->all())->where('is_active', true)->get();

        // The Deputy DPP is often only a position, never a granted role.
        if ($found->isEmpty() && $titleFallback !== []) {
            $found = Employee::with('position')->where('is_active', true)
                ->whereHas('position', function ($q) use ($titleFallback) {
                    $q->where(function ($w) use ($titleFallback) {
                        foreach ($titleFallback as $title) {
                            $w->orWhereRaw('LOWER(title) = ?', [$title]);
                        }
                    });
                })->get();
        }

        return $found->map(fn (Employee $e) => $this->row($e, $label));
    }

    /** @return array{id: string, name: string, position: ?string, role: string} */
    protected function row(Employee $employee, string $role): array
    {
        $employee->loadMissing('position');

        return [
            'id' => $employee->id,
            'name' => $employee->full_name,
            'position' => $employee->position?->title,
            'role' => $role,
        ];
    }
}
