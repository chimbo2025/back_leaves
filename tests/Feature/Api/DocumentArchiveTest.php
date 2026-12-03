<?php

use App\Models\LeaveDocument;
use App\Models\LeaveLetterSnapshot;
use App\Models\LeaveRequest;
use App\Models\WorkflowAssignment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function archiveAuth(string $user): array
{
    return ['Authorization' => 'Bearer '.apiLogin($user)];
}

function submittedSickRequest(): LeaveRequest
{
    $id = test()->postJson('/api/requests', [
        'leave_type_id' => 'lt2', 'start_date' => '2031-09-20', 'end_date' => '2031-09-21',
    ], archiveAuth('u7'))->assertStatus(201)->json('data.id');

    test()->post("/api/requests/{$id}/documents", [
        'file' => UploadedFile::fake()->create('cert.pdf', 20, 'application/pdf'),
        'kind' => 'Medical certificate',
    ], archiveAuth('u7') + ['Accept' => 'application/json'])->assertStatus(201);

    test()->postJson("/api/requests/{$id}/submit", [], archiveAuth('u7'))->assertOk();

    return LeaveRequest::findOrFail($id);
}

beforeEach(fn () => Storage::fake('local'));

it('saves the request letter on submission and the response letter on approval', function () {
    $request = submittedSickRequest();

    expect(LeaveLetterSnapshot::where('leave_request_id', $request->id)->pluck('kind')->all())->toBe(['request']);

    foreach (WorkflowAssignment::where('request_id', $request->id)->orderBy('id')->get() as $step) {
        $user = 'u'.substr($step->assigned_employee_id, 1);
        test()->postJson("/api/requests/{$request->id}/decide", [
            'decision' => 'approved', 'signature_hash' => 'sig', 'is_paid' => true,
        ], archiveAuth($user))->assertOk();
    }

    expect($request->fresh()->status)->toBe('approved')
        ->and(LeaveLetterSnapshot::where('leave_request_id', $request->id)->where('kind', 'request')->count())->toBe(2)
        ->and(LeaveLetterSnapshot::where('leave_request_id', $request->id)->where('kind', 'response')->count())->toBe(1);

    $rows = collect(test()->getJson('/api/documents', archiveAuth('u7'))->assertOk()->json('data'))
        ->where('request_id', $request->id);
    expect($rows->pluck('kind')->unique()->sort()->values()->all())->toContain('request_letter', 'response_letter', 'supporting');

    $response = $rows->firstWhere('kind', 'response_letter');
    test()->getJson("/api/documents/letters/{$response['id']}", archiveAuth('u7'))
        ->assertOk()
        ->assertJsonPath('data.request.status', 'approved')
        ->assertJsonStructure(['data' => ['employee_org' => ['name'], 'nakala', 'signatures', 'assignments']]);

    // An unrelated employee sees neither the list entry nor the letter.
    expect(collect(test()->getJson('/api/documents', archiveAuth('u10'))->json('data'))->where('request_id', $request->id))->toBeEmpty();
    test()->getJson("/api/documents/letters/{$response['id']}", archiveAuth('u10'))->assertStatus(403);
});

it('restores a supporting document that disappeared from disk', function () {
    $request = submittedSickRequest();
    $document = LeaveDocument::where('request_id', $request->id)->firstOrFail();

    Storage::disk('local')->delete($document->file_ref);

    test()->get("/api/requests/{$request->id}/documents/{$document->id}/download", archiveAuth('u7'))->assertOk();
    Storage::disk('local')->assertExists($document->file_ref);
});

it('saves the letters of requests that existed before the archive', function () {
    $request = submittedSickRequest();
    LeaveLetterSnapshot::query()->delete();

    test()->getJson('/api/documents', archiveAuth('u7'))->assertOk();

    expect(LeaveLetterSnapshot::where('leave_request_id', $request->id)->exists())->toBeTrue();
});
