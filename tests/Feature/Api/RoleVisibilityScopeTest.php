<?php

use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\LeaveRequest;
use App\Models\Role;

/**
 * A role can carry a visibility scope: its holders read the leave requests of
 * staff in their own department / division / unit without a separate head
 * appointment. Heads still never see another department's requests unless they
 * sit on that request's approval chain.
 */
function listRefs(string $user): array
{
    return collect(test()->getJson('/api/requests?scope=all&per_page=200', ['Authorization' => 'Bearer '.apiLogin($user)])
        ->assertOk()->json('data.data'))->pluck('ref')->all();
}

it('shows a department-scoped role holder the requests of their own department only', function () {
    // e7 (u7) works in d2 and holds no scope grant: own requests only.
    $own = LeaveRequest::where('employee_id', 'e7')->pluck('ref')->all();
    expect(listRefs('u7'))->toEqualCanonicalizing($own);

    Role::where('id', 'DEPT_HEAD')->update(['visibility_scope' => 'department']);
    EmployeeRole::create(['employee_id' => 'e7', 'role_id' => 'DEPT_HEAD', 'effective_from' => '2020-01-01', 'active' => true]);

    // d2 and the units and regions beneath it (d3, d4, d5 in the seed).
    $tree = ['d2', 'd3', 'd4', 'd5'];
    $deptStaff = Employee::where(fn ($q) => $q->whereIn('department_id', $tree)->orWhereIn('division_id', $tree)->orWhereIn('unit_id', $tree))->pluck('id');
    $expectedInDept = LeaveRequest::whereIn('employee_id', $deptStaff)->pluck('ref')->all();
    $elsewhere = LeaveRequest::whereNotIn('employee_id', $deptStaff)->pluck('ref')->all();

    $seen = listRefs('u7');

    expect($seen)->toContain(...$expectedInDept);
    foreach ($elsewhere as $ref) {
        // Anything outside the department is visible only through the approval chain.
        $onChain = LeaveRequest::where('ref', $ref)->first()->assignments()->where('assigned_employee_id', 'e7')->where('status', '!=', 'skipped')->exists();
        expect(in_array($ref, $seen, true))->toBe($onChain);
    }
});

it('gives nothing when the role has no visibility scope', function () {
    EmployeeRole::create(['employee_id' => 'e7', 'role_id' => 'DEPT_HEAD', 'effective_from' => '2020-01-01', 'active' => true]);
    Role::where('id', 'DEPT_HEAD')->update(['visibility_scope' => null]);

    $mine = LeaveRequest::where('employee_id', 'e7')->orWhereHas('assignments', fn ($a) => $a->where('assigned_employee_id', 'e7')->where('status', '!=', 'skipped'))->pluck('ref')->all();

    expect(listRefs('u7'))->toEqualCanonicalizing($mine);
});

it('saves a role visibility scope and rejects an unknown one', function () {
    $h = ['Authorization' => 'Bearer '.apiLogin('u1')];

    $created = $this->postJson('/api/roles', ['name' => 'Scope Test Head', 'visibility_scope' => 'unit', 'permissions' => ['requests.view']], $h)
        ->assertStatus(201)->json('data');
    expect($created['visibility_scope'])->toBe('unit');

    $this->patchJson("/api/roles/{$created['id']}", ['visibility_scope' => 'galaxy'], $h)->assertStatus(422);
    $this->patchJson("/api/roles/{$created['id']}", ['visibility_scope' => 'department'], $h)->assertOk();
});
