<?php

use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\LeaveReason;
use App\Models\LeaveRequest;
use App\Models\Role;

function reasonAuth(string $user): array
{
    return ['Authorization' => 'Bearer '.apiLogin($user)];
}

function makeRequest(string $user, array $extra = []): int
{
    $res = test()->postJson('/api/requests', array_merge([
        'leave_type_id' => 'lt1',
        'start_date' => now()->addDays(60)->toDateString(),
    ], $extra), reasonAuth($user))->assertStatus(201);

    return (int) $res->json('data.id');
}

it('lets HR add, edit and delete reasons while employees only read the active ones', function () {
    $hr = reasonAuth('u3');

    $created = test()->postJson('/api/leave/reasons', [
        'leave_type_id' => 'lt5',
        'name' => 'Kifo cha baba',
        'description' => 'Siku 3',
        'maximum_days' => 3,
    ], $hr)->assertStatus(201);

    $id = $created->json('data.id');
    expect($created->json('data.code'))->toStartWith('EMERGENCY-');

    test()->patchJson("/api/leave/reasons/{$id}", ['name' => 'Kifo cha baba mzazi', 'active' => false], $hr)
        ->assertOk()
        ->assertJsonPath('data.name', 'Kifo cha baba mzazi');

    // Inactive reasons are hidden from the request form…
    test()->getJson('/api/leave/reasons?leave_type_id=lt5', reasonAuth('u7'))
        ->assertOk()
        ->assertJsonCount(0, 'data');
    // …but still visible to policy editors.
    test()->getJson('/api/leave/reasons?leave_type_id=lt5&all=1', $hr)
        ->assertOk()
        ->assertJsonCount(1, 'data');

    // A plain employee cannot manage reasons.
    test()->postJson('/api/leave/reasons', ['leave_type_id' => 'lt5', 'name' => 'X'], reasonAuth('u7'))
        ->assertStatus(403);

    test()->deleteJson("/api/leave/reasons/{$id}", [], $hr)->assertOk();
    expect(LeaveReason::find($id))->toBeNull();
});

it('requires a reason when the leave type has active reasons and keeps a name snapshot', function () {
    $reason = LeaveReason::create([
        'leave_type_id' => 'lt5', 'code' => 'EMERGENCY-01', 'name' => 'Kufunga ndoa', 'active' => true,
    ]);
    $other = LeaveReason::create([
        'leave_type_id' => 'lt7', 'code' => 'WITHOUT_PAY-01', 'name' => 'Mtumishi kujihusisha na siasa', 'active' => true,
    ]);
    $auth = reasonAuth('u7');
    $start = now()->addDays(30)->toDateString();

    test()->postJson('/api/requests', ['leave_type_id' => 'lt5', 'start_date' => $start], $auth)
        ->assertStatus(422)->assertJsonValidationErrors('leave_reason_id');

    test()->postJson('/api/requests', ['leave_type_id' => 'lt5', 'start_date' => $start, 'leave_reason_id' => $other->id], $auth)
        ->assertStatus(422)->assertJsonValidationErrors('leave_reason_id');

    $ok = test()->postJson('/api/requests', ['leave_type_id' => 'lt5', 'start_date' => $start, 'leave_reason_id' => $reason->id], $auth)
        ->assertStatus(201);

    expect(LeaveRequest::find($ok->json('data.id')))
        ->leave_reason_id->toBe($reason->id)
        ->leave_reason_name->toBe('Kufunga ndoa');

    // Deleting the reason leaves the request readable through its snapshot.
    test()->deleteJson("/api/leave/reasons/{$reason->id}", [], reasonAuth('u3'))->assertOk();
    expect(LeaveRequest::find($ok->json('data.id')))
        ->leave_reason_id->toBeNull()
        ->leave_reason_name->toBe('Kufunga ndoa');
});

it('does not require a reason for a leave type without reasons and stores the destination country', function () {
    $id = makeRequest('u7', ['destination_country' => '  Kenya ']);

    expect(LeaveRequest::find($id)->destination_country)->toBe('Kenya');

    test()->getJson("/api/requests/{$id}", reasonAuth('u7'))
        ->assertOk()
        ->assertJsonPath('destination_country', 'Kenya')
        ->assertJsonPath('leave_reason_name', null);
});

it('sends a Director\'s NAKALA to the Deputy DPP and the DPP', function () {
    $id = makeRequest('u3'); // e3 — Director, Administration & HR

    $names = collect(test()->getJson("/api/requests/{$id}/nakala", reasonAuth('u3'))->assertOk()->json('data'))
        ->pluck('id')->all();

    expect($names)->toBe(['e2', 'e1']);
});

it('sends an HQ staff member\'s NAKALA to their Director and the Deputy DPP', function () {
    $id = makeRequest('u12'); // e12 — HQ, department d1 headed by e3

    $ids = collect(test()->getJson("/api/requests/{$id}/nakala", reasonAuth('u12'))->assertOk()->json('data'))
        ->pluck('id')->all();

    // No approval chain yet (draft): the Director comes from the department head on record.
    expect($ids)->toBe(['e3', 'e2']);
});

function nakalaIds(int $id, string $user): array
{
    return collect(test()->getJson("/api/requests/{$id}/nakala", reasonAuth($user))->assertOk()->json('data'))
        ->pluck('id')->all();
}

function grantProsecutor(string ...$employeeIds): void
{
    Role::firstOrCreate(['id' => 'ROLE_PROSECUTORMWENDESHA_MASHTAKA'], ['name' => 'Prosecutor/Mwendesha Mashtaka', 'active' => true]);

    foreach ($employeeIds as $employeeId) {
        EmployeeRole::create([
            'employee_id' => $employeeId, 'role_id' => 'ROLE_PROSECUTORMWENDESHA_MASHTAKA',
            'effective_from' => '2020-01-01', 'active' => true,
        ]);
    }
}

it('sends a zone staff member\'s NAKALA to the zone head when no Prosecutor role is granted', function () {
    $id = makeRequest('u8'); // e8 — Unguja North (z2), zone head e4

    expect(nakalaIds($id, 'u8'))->toBe(['e4', 'e2']);
});

it('sends a zone staff member\'s NAKALA to their own zone\'s Prosecutor and the Deputy DPP, never another zone\'s', function () {
    grantProsecutor('e4', 'e9'); // e9 prosecutes in another zone (z4)

    expect(nakalaIds(makeRequest('u8'), 'u8'))->toBe(['e4', 'e2']);
});

it('never lists the accounting officer on the NAKALA', function () {
    $id = makeRequest('u8');
    $roles = collect(test()->getJson("/api/requests/{$id}/nakala", reasonAuth('u8'))->assertOk()->json('data'))
        ->pluck('role')->all();

    expect($roles)->not->toContain('Accounting');
});

it('prefers the Prosecutor who heads the zone when several prosecute there', function () {
    grantProsecutor('e4', 'e8');
    Employee::whereKey('e12')->update(['zone_id' => 'z2']);

    expect(nakalaIds(makeRequest('u12'), 'u12'))->toBe(['e4', 'e2']);
});
