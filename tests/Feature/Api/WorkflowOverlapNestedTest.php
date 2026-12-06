<?php

use App\Models\WorkflowDefinition;
use App\Services\WorkflowOverlapGuard;
use Illuminate\Support\Facades\DB;

function overlapExisting(array $departments, ?string $zone = null): void
{
    DB::table('workflow_definitions')->where('leave_type_id', 'lt5')->update(['is_active' => false]);

    $def = WorkflowDefinition::create([
        'id' => 'wf_overlap_existing',
        'leave_type_id' => 'lt5',
        'workflow_title' => 'Existing',
        'version' => 990,
        'min_duration_days' => 1,
        'max_duration_days' => null,
        'zone_id' => $zone,
        'department_id' => $departments[0] ?? null,
        'is_active' => true,
        'effective_from' => now()->subYear()->toDateString(),
        'effective_to' => null,
        'created_by' => 'u1',
    ]);
    $def->departments()->sync($departments);
}

function overlapCandidate(array $departments, ?string $zone = null): ?string
{
    return app(WorkflowOverlapGuard::class)->findConflict([
        'leave_type_id' => 'lt5',
        'department_ids' => $departments,
        'zone_id' => $zone,
        'min_duration_days' => 1,
        'max_duration_days' => null,
        'is_active' => true,
    ])?->id;
}

it('lets a workflow on a department coexist with one on a unit inside it', function () {
    // d4 sits inside d2: the unit-level chain wins for its own staff, so the
    // department-level chain is not ambiguous with it.
    overlapExisting(['d4']);

    expect(overlapCandidate(['d2']))->toBeNull();
    expect(overlapCandidate(['d2', 'd5']))->toBeNull();
});

it('still refuses a second workflow on the very same placement', function () {
    overlapExisting(['d4']);

    expect(overlapCandidate(['d4']))->toBe('wf_overlap_existing');
    expect(overlapCandidate(['d2', 'd4']))->toBe('wf_overlap_existing');
});

it('treats a zone-narrowed workflow as more specific than the same scope without a zone', function () {
    overlapExisting(['d4']);

    expect(overlapCandidate(['d4'], 'z2'))->toBeNull();
});

it('refuses two office-wide workflows but not office-wide next to a placement', function () {
    overlapExisting([]);

    expect(overlapCandidate([]))->toBe('wf_overlap_existing');
    expect(overlapCandidate(['d4']))->toBeNull();
});
