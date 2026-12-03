<?php

use App\Models\ApprovalRole;
use App\Models\EmployeeRole;
use App\Models\Role;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

function roleAuth(string $user): array
{
    return ['Authorization' => 'Bearer '.apiLogin($user)];
}

it('stops an administrator granting a permission they do not hold', function () {
    $hr = roleAuth('u3');
    $codes = Role::find('HR')->permissions()->pluck('code')->all();

    // HR does not hold leave_payouts.mark_paid: not for its own role, nor a new one.
    test()->patchJson('/api/roles/HR', ['permissions' => [...$codes, 'leave_payouts.mark_paid']], $hr)
        ->assertStatus(422)->assertJsonValidationErrors('permissions');
    test()->postJson('/api/roles', ['name' => 'Sneaky', 'permissions' => ['leave_payouts.mark_paid']], $hr)
        ->assertStatus(422);
    // Nor may it strip one it does not hold from another role.
    test()->patchJson('/api/roles/ACCOUNTING', ['permissions' => []], $hr)->assertStatus(422);

    // The final authority may.
    test()->patchJson('/api/roles/HR', ['permissions' => [...$codes, 'leave_payouts.mark_paid']], roleAuth('u1'))->assertOk();
});

it('never lets the final authority lose permission administration', function () {
    test()->patchJson('/api/roles/FINAL_AUTHORITY', ['permissions' => ['requests.view']], roleAuth('u1'))
        ->assertStatus(422)->assertJsonValidationErrors('permissions');
});

it('moves catalog workflow steps when a role is replaced on archive', function () {
    $hr = roleAuth('u3');
    test()->postJson('/api/roles', ['id' => 'ROLE_LEGAL_REVIEW', 'name' => 'Legal Review'], $hr)->assertStatus(201);
    ApprovalRole::create(['id' => 'legal_review', 'code' => 'legal_review', 'name' => 'Legal Review', 'resolution_type' => 'employee_approval_roles', 'is_active' => true]);

    $stepId = DB::table('workflow_steps')->insertGetId([
        'workflow_def_id' => 'wf_annual', 'step_order' => 9, 'role_required' => null,
        'approval_role_id' => 'legal_review', 'approver_employee_id' => 'e7',
        'sla_days' => 2, 'is_mandatory' => true, 'escalation_after_sla' => false,
    ]);

    // The step only names the approval role; archiving still has to notice it.
    test()->deleteJson('/api/roles/ROLE_LEGAL_REVIEW', [], $hr)->assertStatus(422);
    test()->deleteJson('/api/roles/ROLE_LEGAL_REVIEW', ['reassign_to' => 'HR'], $hr)->assertOk();

    $step = DB::table('workflow_steps')->find($stepId);
    expect($step->approval_role_id)->toBe('hr_reviewer')
        ->and($step->role_required)->toBe('HR')
        ->and($step->approver_employee_id)->toBeNull();
});

it('gates the leave payments page through the matrix', function () {
    test()->getJson('/api/leave-payouts', roleAuth('u10'))->assertOk()->assertJsonPath('can_mark', false);

    $permission = DB::table('permissions')->where('code', 'leave_payouts.view')->value('id');
    DB::table('role_permissions')->where('permission_id', $permission)
        ->whereIn('role_id', EmployeeRole::where('employee_id', 'e10')->pluck('role_id'))->delete();
    Cache::flush();

    test()->getJson('/api/leave-payouts', roleAuth('u10'))->assertStatus(403);
});
