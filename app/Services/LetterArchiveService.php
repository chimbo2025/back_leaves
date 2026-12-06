<?php

namespace App\Services;

use App\Models\ApprovalAction;
use App\Models\ApprovalSignature;
use App\Models\Employee;
use App\Models\LeaveLetterSnapshot;
use App\Models\LeaveRequest;

/**
 * Saves the employee's request letter and the response letter into the document
 * history. A snapshot freezes everything the letter prints (names, positions,
 * NAKALA, signatures), so later staff changes never rewrite an old letter.
 */
class LetterArchiveService
{
    public function __construct(
        protected NakalaService $nakala,
        protected LeaveApprovalSignatureService $signatures,
    ) {}

    /**
     * Save a new version of whichever letters the request currently has. A
     * letter that has not changed since its last version is not saved again.
     */
    public function archive(LeaveRequest $request, ?string $actorEmployeeId = null): void
    {
        $request = $request->fresh(['employee.position', 'employee.department', 'employee.division', 'employee.unit', 'employee.zone', 'leaveType']);

        if (! $request || $request->status === 'draft') {
            return;
        }

        $data = $this->snapshotData($request);

        $this->save($request, LeaveLetterSnapshot::KIND_REQUEST, $data, $actorEmployeeId);

        if ($request->status === 'approved') {
            $this->save($request, LeaveLetterSnapshot::KIND_RESPONSE, $data, $actorEmployeeId);
        }
    }

    /** Never lets an archiving problem undo or block the action that caused it. */
    public function archiveQuietly(LeaveRequest $request, ?string $actorEmployeeId = null): void
    {
        try {
            $this->archive($request, $actorEmployeeId);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function save(LeaveRequest $request, string $kind, array $data, ?string $actorEmployeeId): void
    {
        $hash = hash('sha256', json_encode($data));
        $latest = LeaveLetterSnapshot::where('leave_request_id', $request->id)
            ->where('kind', $kind)
            ->orderByDesc('version')
            ->first(['version', 'content_hash']);

        if ($latest && $latest->content_hash === $hash) {
            return;
        }

        LeaveLetterSnapshot::create([
            'leave_request_id' => $request->id,
            'kind' => $kind,
            'version' => ($latest->version ?? 0) + 1,
            'reference' => $request->reference_number ?: $request->ref,
            'status' => $request->status,
            'data' => $data,
            'content_hash' => $hash,
            'created_by_employee_id' => $actorEmployeeId,
        ]);
    }

    /** @return array<string,mixed> */
    protected function snapshotData(LeaveRequest $request): array
    {
        $assignments = $request->assignments()->with(['assignee', 'step.approvalRole'])->get();
        $decisions = ApprovalAction::whereIn('assignment_id', $assignments->pluck('id'))
            ->orderBy('id')
            ->get()
            ->keyBy('assignment_id');

        $employee = $request->employee;

        return [
            'request' => [
                'id' => $request->id,
                'ref' => $request->ref,
                'reference_number' => $request->reference_number,
                'employee_id' => $request->employee_id,
                'leave_type_id' => $request->leave_type_id,
                'start_date' => $request->start_date?->toDateString(),
                'end_date' => $request->end_date?->toDateString(),
                'days' => $request->days,
                'approved_days' => $request->approved_days,
                'request_body' => $request->request_body,
                'letter_body' => $request->letter_body,
                'letter_issued_at' => $request->letter_issued_at?->toDateString(),
                'is_paid' => $request->is_paid,
                'reason' => $request->reason,
                'leave_reason_name' => $request->leave_reason_name,
                'destination_country' => $request->destination_country,
                'status' => $request->status,
                'created_at' => $request->created_at?->toDateString(),
                'submitted_at' => $request->submitted_at?->toDateString(),
                'decided_at' => $request->decided_at?->toDateString(),
            ],
            'employee_org' => [
                'name' => $employee?->full_name,
                'title' => $employee?->position?->title,
                'department' => $employee?->department?->name,
                'division' => $employee?->division?->name,
                'unit' => $employee?->unit?->name,
                'zone' => $employee?->zone?->name,
            ],
            'leave_type' => [
                'name' => $request->leaveType?->name,
                'swahili' => $request->leaveType?->swahili,
            ],
            'assignments' => $assignments->map(fn ($a) => [
                'role' => $a->assigned_role_id,
                'role_label' => $a->step?->approvalRole?->name ?? $a->assigned_role_id,
                'assignee_id' => $a->assigned_employee_id,
                'assignee_name' => $a->assignee?->full_name,
                'assignee_title' => $a->assignee?->position?->title,
                'status' => $a->status,
                'decision' => $decisions->get($a->id)?->decision,
                'decided_at' => $a->decided_at?->toDateString(),
            ])->values()->all(),
            'nakala' => $this->nakala->recipients($request),
            'signatures' => $this->seals($request),
        ];
    }

    /** The signature seals in the shape the letter views read. */
    public function seals(LeaveRequest $request): array
    {
        $seals = ApprovalSignature::where('leave_request_id', $request->id)
            ->orderBy('signed_at')
            ->orderBy('id')
            ->get();

        $names = Employee::whereIn('id', $seals->pluck('actor_id')->unique())->pluck('full_name', 'id');

        return $seals->map(fn (ApprovalSignature $seal) => [
            'id' => $seal->id,
            'actor_id' => $seal->actor_id,
            'actor_name' => $names->get($seal->actor_id),
            'approval_action' => $seal->approval_action,
            // The workflow step that was signed, so the letter can find HR's
            // signature even when a delegate or a shared-queue holder signed.
            'step_role' => $seal->metadata_json['actor_role'] ?? null,
            'signature_type' => $seal->signature_type,
            'signature_hash' => $seal->signature_hash,
            'signature_hash_prefix' => substr((string) $seal->signature_hash, 0, 12),
            'signed_at' => $seal->signed_at?->toDateTimeString(),
            // Null for decisions made before the image was captured (or when
            // the ceremony supplied only the opaque attestation hash).
            'image_data_url' => $this->signatures->imageDataUrl($seal),
        ])->values()->all();
    }
}
