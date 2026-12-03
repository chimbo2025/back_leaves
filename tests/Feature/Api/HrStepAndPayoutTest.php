<?php

use App\Models\ApprovalRole;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\LeaveDocument;
use App\Models\LeaveRequest;
use App\Models\Notification;
use App\Models\WorkflowAssignment;

function bearer(string $user): array
{
    return ['Authorization' => 'Bearer '.apiLogin($user)];
}

/**
 * A request routed: first approver (e6) → HR (e3) → final authority (e1),
 * built directly so the test does not depend on the seeded workflow shape.
 */
function routedRequest(): LeaveRequest
{
    $id = test()->postJson('/api/requests', [
        'leave_type_id' => 'lt1',
        'start_date' => now()->addDays(60)->toDateString(),
    ], bearer('u7'))->assertStatus(201)->json('data.id');

    $request = LeaveRequest::findOrFail($id);
    $request->update(['status' => 'under_review', 'current_owner_id' => 'e6']);
    foreach ([['e6', 'SUPERVISOR', 'pending'], ['e3', 'HR', 'queued'], ['e1', 'FINAL_AUTHORITY', 'queued']] as [$emp, $role, $status]) {
        WorkflowAssignment::create([
            'request_id' => $id, 'step_id' => null, 'assigned_employee_id' => $emp,
            'assigned_role_id' => $role, 'status' => $status, 'due_at' => now()->addDays(3),
        ]);
    }

    return $request;
}

function approveAs(string $user, LeaveRequest $request, array $extra = [])
{
    return test()->postJson("/api/requests/{$request->id}/decide", array_merge([
        'decision' => 'approved', 'signature_hash' => 'sig-'.$user,
    ], $extra), bearer($user));
}

function returnDate(LeaveRequest $request, int $days = 9): string
{
    return $request->start_date->copy()->addDays($days)->toDateString();
}

it('lets HR set the return date, days and paid status for the later approvers to keep', function () {
    $request = routedRequest();
    $end = returnDate($request);

    // The first approver cannot set the period.
    approveAs('u6', $request, ['end_date' => $end])->assertStatus(422);
    approveAs('u6', $request, ['comments' => 'Sawa', 'is_paid' => false])->assertOk();
    expect($request->fresh()->is_paid)->toBeNull();

    // HR must decide both the date and the payment.
    approveAs('u3', $request, ['is_paid' => true])->assertStatus(422);
    approveAs('u3', $request, ['end_date' => $end])->assertStatus(422);
    approveAs('u3', $request, ['end_date' => $end, 'approved_days' => 7, 'is_paid' => true, 'comments' => 'Salio linatosha'])->assertOk();

    expect($request->fresh())
        ->status->toBe('under_review')
        ->approved_days->toBe(7)
        ->is_paid->toBeTrue()
        ->letter_body->toBeNull()
        ->and($request->fresh()->end_date->toDateString())->toBe($end);

    // The last approver writes the letter but cannot move HR's decisions.
    approveAs('u1', $request, ['end_date' => returnDate($request, 12)])->assertStatus(422);
    approveAs('u1', $request, [
        'is_paid' => false, 'approved_days' => 3,
        'reference_number' => 'DPP/1', 'letter_body' => 'Ombi lako limeidhinishwa.',
    ])->assertOk();

    expect($request->fresh())
        ->status->toBe('approved')
        ->approved_days->toBe(7)
        ->is_paid->toBeTrue()
        ->reference_number->toBe('DPP/1')
        ->letter_body->toBe('Ombi lako limeidhinishwa.');

    // The letter picks HR's signature by the step that was signed.
    $seals = collect(test()->getJson("/api/requests/{$request->id}/signatures", bearer('u7'))->assertOk()->json('data'));
    expect($seals->firstWhere('step_role', 'HR')['actor_id'])->toBe('e3');
});

it('has HR assess first and prepare the response letter at a second HR step', function () {
    $request = routedRequest();
    // first approver → HR → HR again (letter) → final authority
    WorkflowAssignment::where('request_id', $request->id)->where('assigned_role_id', 'FINAL_AUTHORITY')->delete();
    foreach ([['e3', 'HR'], ['e1', 'FINAL_AUTHORITY']] as [$emp, $role]) {
        WorkflowAssignment::create([
            'request_id' => $request->id, 'step_id' => null, 'assigned_employee_id' => $emp,
            'assigned_role_id' => $role, 'status' => 'queued', 'due_at' => now()->addDays(3),
        ]);
    }
    $end = returnDate($request);

    approveAs('u6', $request)->assertOk();
    approveAs('u3', $request, ['end_date' => $end, 'is_paid' => true])->assertOk();

    // The second HR step cannot re-assess, but writes the letter.
    approveAs('u3', $request, ['end_date' => returnDate($request, 12)])->assertStatus(422);
    approveAs('u3', $request, [
        'is_paid' => false, 'approved_days' => 2,
        'reference_number' => 'DPP/7', 'letter_body' => 'Barua ya HR.',
    ])->assertOk();

    expect($request->fresh())
        ->status->toBe('under_review')
        ->is_paid->toBeTrue()
        ->reference_number->toBe('DPP/7')
        ->letter_body->toBe('Barua ya HR.');

    // A later approver only approves; HR's letter stays.
    approveAs('u1', $request)->assertOk();

    expect($request->fresh())
        ->status->toBe('approved')
        ->reference_number->toBe('DPP/7')
        ->letter_body->toBe('Barua ya HR.');
});

it('re-opens the HR step on resubmission when HR returned the request', function () {
    $requester = bearer('u7');
    $id = test()->postJson('/api/requests', [
        'leave_type_id' => 'lt2', 'start_date' => '2031-09-20', 'end_date' => '2031-09-21',
    ], $requester)->assertStatus(201)->json('data.id');

    LeaveDocument::create([
        'request_id' => $id, 'file_ref' => 'documents/cert.pdf', 'document_type' => 'Medical certificate',
        'name' => 'cert.pdf', 'size' => '96 KB', 'uploaded_by_user_id' => 'u7', 'uploaded_at' => now(),
    ]);
    test()->postJson("/api/requests/{$id}/submit", [], $requester)->assertOk();

    $request = LeaveRequest::findOrFail($id);
    approveAs('u6', $request)->assertOk();
    test()->postJson("/api/requests/{$id}/decide", ['decision' => 'returned', 'comments' => 'Rekebisha'], bearer('u3'))->assertOk();
    test()->postJson("/api/requests/{$id}/resubmit", [], $requester)->assertOk();

    $current = WorkflowAssignment::where('request_id', $id)->where('status', 'pending')->orderBy('id')->first();
    expect($current->assigned_role_id)->toBe('HR');
});

it('shows the employee leave history to the current approver', function () {
    $request = routedRequest();

    test()->getJson("/api/requests/{$request->id}/approval-insight", bearer('u6'))
        ->assertOk()
        ->assertJsonStructure(['data' => ['history']]);
});

it('records who marked a paid leave as paid and shows it to those concerned', function () {
    $request = routedRequest();
    $end = returnDate($request);
    approveAs('u6', $request)->assertOk();
    approveAs('u3', $request, ['end_date' => $end, 'is_paid' => true])->assertOk();

    EmployeeRole::create(['employee_id' => 'e12', 'role_id' => 'ACCOUNTING', 'effective_from' => '2020-01-01', 'active' => true]);

    // Not approved yet: nothing to settle.
    test()->postJson("/api/leave-payouts/{$request->id}/mark-paid", [], bearer('u12'))->assertStatus(422);

    approveAs('u1', $request)->assertOk();
    expect(Notification::where('recipient_employee_id', 'e12')->where('event_type', 'payment_handoff')->exists())->toBeTrue();

    // The requester cannot mark it.
    test()->postJson("/api/leave-payouts/{$request->id}/mark-paid", [], bearer('u7'))->assertStatus(403);

    // Accounting reads the letter data and records the payment once.
    test()->getJson("/api/requests/{$request->id}/nakala", bearer('u12'))->assertOk();
    test()->postJson("/api/leave-payouts/{$request->id}/mark-paid", ['note' => 'Benki'], bearer('u12'))
        ->assertOk()
        ->assertJsonPath('data.paid_marked_by_name', Employee::find('e12')->full_name);
    test()->postJson("/api/leave-payouts/{$request->id}/mark-paid", [], bearer('u12'))->assertStatus(422);

    expect($request->fresh()->paid_marked_at)->not->toBeNull();

    // Requester, first approver, HR, DPP and Deputy DPP all see it.
    foreach (['u7', 'u6', 'u3', 'u1', 'u2'] as $user) {
        $ids = collect(test()->getJson('/api/leave-payouts', bearer($user))->assertOk()->json('data'))->pluck('id');
        expect($ids)->toContain($request->id);
    }
    expect(Notification::where('recipient_employee_id', 'e7')->where('event_type', 'leave_paid')->exists())->toBeTrue();

    // An unrelated employee does not.
    expect(test()->getJson('/api/leave-payouts', bearer('u10'))->json('data'))->toBe([]);

    // HR follows payments but does not record them.
    test()->postJson("/api/leave-payouts/{$request->id}/mark-paid", [], bearer('u3'))->assertStatus(403);
});
