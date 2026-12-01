<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DecideRequest;
use App\Http\Requests\StoreLeaveRequest;
use App\Models\Employee;
use App\Models\LeaveDocument;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\ApprovalAction;
use App\Models\ApprovalSignature;
use App\Models\WorkflowAssignment;
use App\Services\AccessScopeService;
use App\Services\AuditService;
use App\Services\CaseHandoverService;
use App\Services\LeaveApprovalSignatureService;
use App\Services\LeaveRequestService;
use App\Services\NakalaService;
use App\Services\PermissionService;
use App\Services\PolicyService;
use App\Services\WorkflowResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class RequestController extends Controller
{
    public function __construct(
        protected LeaveRequestService $service,
        protected WorkflowResolver $resolver,
        protected CaseHandoverService $caseService,
        protected PermissionService $permissions,
        protected AccessScopeService $accessScope,
        protected AuditService $audit,
        protected LeaveApprovalSignatureService $signatures,
    ) {}

    /**
     * `scope=all` is a client-side filter hint, never proof of access. The
     * requests.view check still applies, and the result set is then constrained
     * to the caller's zone/department scope unless they hold
     * requests.view_cross_zone. This is what closes the nationwide leak where
     * any requests.view holder could read every request nationwide.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($request->input('scope') === 'all' && ! $this->permissions->can($user, 'requests', 'view')) {
            return response()->json(['message' => 'Ruhusa haipo: requests.view.'], 403);
        }

        $query = LeaveRequest::with([
            'employee.position',
            'employee.department',
            'employee.division',
            'employee.unit',
            'employee.zone',
            'leaveType',
            'policy',
            'currentOwner',
            'assignments.assignee',
            'assignments.step.approvalRole',
        ]);

        if ($request->input('scope') === 'all') {
            $this->accessScope->applyLeaveRequestScope($query, $user);
        } else {
            $query->where('employee_id', $user->employee?->id);
        }

        $paginator = $query->latest()->paginate((int) $request->input('per_page', 20));

        // Merge the latest decision per assignment onto the raw models so the
        // compact list payload carries the same decision/decision_comment keys
        // as resource() — without this the in-flight chain view cannot show why
        // earlier approvers signed off. Transient attributes (not persisted).
        $assignmentIds = $paginator->getCollection()
            ->flatMap(fn ($leaveRequest) => $leaveRequest->assignments->pluck('id'))
            ->unique()
            ->values();

        if ($assignmentIds->isNotEmpty()) {
            $latestActions = ApprovalAction::whereIn('assignment_id', $assignmentIds)
                ->orderByDesc('id')
                ->get()
                ->groupBy('assignment_id')
                ->map(fn ($rows) => $rows->first());

            $viewerEmployeeId = $user->employee?->id;

            foreach ($paginator->getCollection() as $leaveRequest) {
                // Same rule as resource(): the requester sees the reason for a
                // return/rejection, never the private commentary on approvals.
                $isRequester = $viewerEmployeeId !== null && $leaveRequest->employee_id === $viewerEmployeeId;

                foreach ($leaveRequest->assignments as $assignment) {
                    $latest = $latestActions->get($assignment->id);
                    $decision = $latest?->decision;
                    $revealComment = ! $isRequester || in_array($decision, ['rejected', 'returned'], true);

                    $assignment->setAttribute('decision', $decision);
                    $assignment->setAttribute('decision_comment', $revealComment ? $latest?->comments : null);
                }
            }
        }

        // Attach the documents each caller is allowed to see. The relation is
        // NOT eager-loaded, so this transient attribute is what serialises
        // (an eager-loaded relation would win and leak raw file_ref paths).
        foreach ($paginator->getCollection() as $leaveRequest) {
            $leaveRequest->setAttribute('documents', $this->visibleDocuments($leaveRequest));
            // Requester snapshot for the letters — present on every row so the
            // preview does not depend on the viewer's scoped employee list.
            $leaveRequest->setAttribute('employee_org', $this->employeeOrg($leaveRequest->employee));
            $leaveRequest->setAttribute('paid_marked_by_name', $leaveRequest->paid_marked_by ? $leaveRequest->paidMarker()->value('full_name') : null);
        }

        return response()->json(['data' => $paginator]);
    }

    public function store(StoreLeaveRequest $request): JsonResponse
    {
        $draft = $this->service->createDraft($request->user()->employee->id, $request->validated());
        $draft->load(['employee.position', 'employee.department', 'employee.division', 'employee.unit', 'employee.zone', 'leaveType']);
        $draft->setAttribute('employee_org', $this->employeeOrg($draft->employee));

        return response()->json(['data' => $draft], 201);
    }

    /** Requester edits their own draft before submission (frontend updateRequest). */
    public function update(StoreLeaveRequest $form, LeaveRequest $leaveRequest): JsonResponse
    {
        if ($leaveRequest->employee_id !== $form->user()->employee?->id) {
            return response()->json(['message' => 'Unaweza kuhariri maombi yako mwenyewe pekee.'], 403);
        }

        $updated = $this->service->updateDraft($leaveRequest, $form->user()->employee->id, $form->validated());

        return response()->json(['data' => $this->resource($updated)]);
    }

    public function show(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('view', $leaveRequest);

        return response()->json($this->resource($leaveRequest));
    }

    public function submit(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        if ($leaveRequest->employee_id !== $request->user()->employee?->id) {
            return response()->json(['message' => 'Unaweza kuwasilisha maombi yako mwenyewe pekee.'], 403);
        }

        $updated = $this->service->submit($leaveRequest, $request->user()->id);

        return response()->json(['data' => $this->resource($updated), 'workflow' => $this->chain($updated)]);
    }

    public function resubmit(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        if ($leaveRequest->employee_id !== $request->user()->employee?->id) {
            return response()->json(['message' => 'Unaweza kuwasilisha tena maombi yako mwenyewe pekee.'], 403);
        }

        $updated = $this->service->resubmit($leaveRequest, $request->user()->id);

        return response()->json(['data' => $this->resource($updated), 'workflow' => $this->chain($updated)]);
    }

    /**
     * Only the current step's assignee may decide (blueprint §2.2 — the
     * system never auto-moves a request). HR may not override ownership.
     */
    public function decide(Request $request, LeaveRequest $leaveRequest, DecideRequest $form): JsonResponse
    {
        $actor = $request->user()->employee;
        $outcome = $this->service->decide(
            $leaveRequest,
            $actor,
            $form->decision,
            $form->comments,
            $form->end_date,
            [
                'signature_hash' => $form->validated('signature_hash'),
                'signature_type' => $form->validated('signature_type'),
                'signature_image' => $form->validated('signature_image'),
                'is_paid' => $form->validated('is_paid'),
                'reference_number' => $form->validated('reference_number'),
                'approved_days' => $form->validated('approved_days'),
                'letter_body' => $form->validated('letter_body'),
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]
        );

        return response()->json([
            'message' => $outcome['toast'],
            'blocked_by_handover' => $outcome['blocked_by_handover'],
            'data' => $this->resource($leaveRequest->fresh(['employee', 'leaveType', 'policy', 'assignments', 'currentOwner'])),
        ]);
    }

    /**
     * The approval signature seals for this request — one per recorded
     * decision, oldest first. The letter renders the drawn/uploaded image
     * for each distinct signer inline, so this payload carries the image
     * bytes as data URLs; it is small (one mark per approver) and only
     * leaves the server for people the caller is already allowed to see.
     */
    public function signatures(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('view', $leaveRequest);

        $seals = ApprovalSignature::where('leave_request_id', $leaveRequest->id)
            ->orderBy('signed_at')
            ->orderBy('id')
            ->get();

        $names = Employee::whereIn('id', $seals->pluck('actor_id')->unique())->pluck('full_name', 'id');

        $data = $seals->map(fn (ApprovalSignature $seal) => [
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
        ])->values();

        return response()->json(['data' => $data]);
    }

    /** NAKALA (copy-to) recipients printed on the response letter. */
    public function nakala(Request $request, LeaveRequest $leaveRequest, NakalaService $nakala): JsonResponse
    {
        $this->authorize('view', $leaveRequest);

        return response()->json(['data' => $nakala->recipients($leaveRequest)]);
    }

    /**
     * Spec-compatible decision aliases: POST /api/approvals/{id}/approve,
     * /reject, /return. They share the exact validation, ownership, permission
     * and signature path as /requests/{id}/decide (DecideRequest fills the
     * decision from the route), so no second approval implementation exists.
     */
    public function approve(Request $request, LeaveRequest $leaveRequest, DecideRequest $form): JsonResponse
    {
        return $this->decide($request, $leaveRequest, $form);
    }

    public function reject(Request $request, LeaveRequest $leaveRequest, DecideRequest $form): JsonResponse
    {
        return $this->decide($request, $leaveRequest, $form);
    }

    public function returnForCorrection(Request $request, LeaveRequest $leaveRequest, DecideRequest $form): JsonResponse
    {
        return $this->decide($request, $leaveRequest, $form);
    }

    public function withdraw(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        if ($leaveRequest->employee_id !== $request->user()->employee?->id) {
            return response()->json(['message' => 'Unaweza kuondoa maombi yako mwenyewe pekee.'], 403);
        }
        if (! in_array($leaveRequest->status, ['draft', 'submitted', 'under_review'], true)) {
            throw ValidationException::withMessages(['status' => 'Ni maombi ya rasimu, yaliyowasilishwa, au yanayokaguliwa pekee yanayoweza kuondolewa.']);
        }

        return response()->json(['data' => $this->service->withdraw($leaveRequest, $request->user()->id)]);
    }

    /**
     * True deletion — but ONLY for drafts. Anything that ever entered
     * approval is audit history and may only be withdrawn (a status
     * change), never removed. Ownership mirrors submit/withdraw: the
     * applicant acts on their own record; no scope-based delete exists,
     * because a draft has never been routed to anyone.
     *
     * No route permission code by design (same doctrine as decide): the
     * capability is ownership-intrinsic — deleting your own unsubmitted
     * draft needs no role grant, and the controller enforces both guards.
     */
    public function destroy(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        if ($leaveRequest->employee_id !== $request->user()->employee?->id) {
            return response()->json(['message' => 'Unaweza kufuta maombi yako mwenyewe pekee.'], 403);
        }
        if ($leaveRequest->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Ni maombi ya rasimu pekee yanayoweza kufutwa. Maombi yaliyowasilishwa yanabaki kwenye kumbukumbu za ukaguzi.']);
        }

        $this->service->destroyDraft($leaveRequest, $request->user()->id);

        return response()->json(['message' => 'Rasimu imefutwa.', 'id' => $leaveRequest->id]);
    }

    /**
     * Permanently delete a request and its approval chain.
     *
     * Requires leave_requests.force_delete and a mandatory reason. Documents
     * are detached and preserved (request_id = NULL) before the row goes;
     * payment cases are preserved by their NULL-on-delete request pointer.
     * The audit ledger records leave_request_force_deleted before deletion.
     */
    public function forceDelete(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('forceDelete', $leaveRequest);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $id = $leaveRequest->id;
        $ref = $leaveRequest->ref;
        $employeeId = $leaveRequest->employee_id;
        $status = $leaveRequest->status;

        $documentCount = $leaveRequest->documents()->count();
        $paymentCaseCount = DB::table('leave_payment_cases')
            ->where('leave_request_id', $id)
            ->count();

        DB::transaction(function () use ($request, $leaveRequest, $id, $ref, $employeeId, $status, $documentCount, $paymentCaseCount, $data) {
            // Evidence survives the request: detach instead of cascading.
            DB::table('leave_documents')->where('request_id', $id)->update(['request_id' => null]);

            $this->audit->append('leave_request', (string) $id, 'leave_request_force_deleted', $request->user()->id, [
                'ref' => $ref,
                'employee_id' => $employeeId,
                'status' => $status,
                'detached_documents' => $documentCount,
                'preserved_payment_cases' => $paymentCaseCount,
            ], $data['reason']);

            // Cascades: assignments, approval actions, signatures, request
            // dates, returns and official letters. Payment cases and balance
            // transactions keep their history through NULL-on-delete pointers.
            $leaveRequest->delete();
        });

        return response()->json([
            'message' => "{$ref} imefutwa kabisa.",
            'id' => $id,
            'detached_documents' => $documentCount,
            'preserved_payment_cases' => $paymentCaseCount,
        ]);
    }

    /** Resolved approval chain preview for the submit confirmation modal. */
    public function workflow(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        // The chain exposes named assignees and step history, so it is scoped
        // exactly like the request itself rather than open to any signed-in user.
        $this->authorize('view', $leaveRequest);

        return response()->json(['data' => $this->chain($leaveRequest)]);
    }

    /** Shared annual balance and annual-payment-cycle insight for the approver. */
    public function approvalInsight(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('view', $leaveRequest);

        $employee = $leaveRequest->employee;
        $annualType = LeaveType::where('code', 'ANNUAL')->first();
        if (! $employee || ! $annualType) {
            return response()->json(['data' => ['annual_balance' => null, 'annual_request_number' => null, 'payment_eligible' => false]]);
        }

        $policy = app(PolicyService::class);
        $ordinal = $policy->annualRequestOrdinal($leaveRequest);

        // The employee's earlier leave records, for whoever is deciding now
        // (HR sizes the grant from them). Not exposed to other readers.
        $viewer = $request->user();
        $viewerId = $viewer->employee?->id;
        $mayReadHistory = $viewerId === $employee->id
            || $leaveRequest->assignments()->where('status', 'pending')->where('assigned_employee_id', $viewerId)->exists()
            || $this->permissions->can($viewer, 'requests', 'view_cross_zone');

        $history = ! $mayReadHistory ? [] : LeaveRequest::with('leaveType')
            ->where('employee_id', $employee->id)
            ->where('id', '!=', $leaveRequest->id)
            ->where('status', '!=', 'draft')
            ->orderByDesc('start_date')
            ->limit(50)
            ->get()
            ->map(fn (LeaveRequest $r) => [
                'id' => $r->id,
                'ref' => $r->ref,
                'leave_type' => $r->leaveType?->name,
                'reason' => $r->leave_reason_name ?? $r->reason,
                'start_date' => $r->start_date?->toDateString(),
                'end_date' => $r->end_date?->toDateString(),
                'days' => $r->approved_days ?? $r->days,
                'status' => $r->status,
                'is_paid' => $r->is_paid,
                'paid_marked_at' => $r->paid_marked_at?->toIso8601String(),
            ])->values();

        return response()->json(['data' => [
            'history' => $history,
            'annual_balance' => $policy->balanceFor($employee->id, $annualType->id),
            'annual_request_number' => $ordinal,
            'payment_eligible' => $ordinal !== null && $ordinal % 2 === 0,
            'balance_breakdown' => $policy->balanceBreakdown($employee, $annualType->id),
        ]]);
    }

    /**
     * Approval-chain preview for the new-request form. Resolution runs the
     * SAME WorkflowResolver as submission, so the preview cannot drift from
     * the chain that is later persisted — no client-side approximation.
     *
     * Authorization deliberately uses only the scope branch of the view
     * policy: ownership alone proves nothing here, because a plain
     * SELF_SERVICE requester would otherwise read the full chain of
     * approvers (names, roles, delegation hops) before anyone has been asked
     * to act. Scoped officers — the callers who create requests for others —
     * are exactly the ones who may see it.
     */
    public function previewChain(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'string', 'exists:employees,id'],
            'leave_type_id' => ['required', 'string', 'exists:leave_types,id'],
            // Open-ended requests (return date set at approval) preview with
            // a null duration, exactly like the draft submission will see.
            'days' => ['nullable', 'integer', 'min:1', 'max:730'],
        ]);

        $employee = Employee::findOrFail($data['employee_id']);
        $scope = $this->accessScope->forUser($request->user(), AccessScopeService::REQUESTS);

        if (! $this->accessScope->coversEmployee($scope, $employee)) {
            return response()->json(['message' => 'Huna ufikiaji wa mtumishi huyu.'], 403);
        }

        $draft = new LeaveRequest([
            'employee_id' => $employee->id,
            'leave_type_id' => $data['leave_type_id'],
            'days' => $data['days'] ?? null,
        ]);

        return response()->json(['data' => $this->resolver->resolveWorkflow($draft)]);
    }

    public function attachDocument(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('update', $leaveRequest);

        // Supporting documents arrive as whatever the court/HR office has:
        // PDFs, scanned images and the occasional Word file. Rejecting the
        // whole upload for a .docx made the form look broken, so accept the
        // common office formats and allow up to 10 MB.
        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png,webp', 'max:10240'],
            'kind' => ['nullable', 'string', 'max:60'],
        ]);

        $path = $request->file('file')->store('documents/'.$leaveRequest->id, 'local');
        $doc = LeaveDocument::create([
            'request_id' => $leaveRequest->id,
            'file_ref' => $path,
            'document_type' => $request->input('kind', 'supporting'),
            'name' => $request->file('file')->getClientOriginalName(),
            'size' => (string) $request->file('file')->getSize(),
            'uploaded_by_user_id' => $request->user()->id,
            'uploaded_at' => now(),
        ]);

        return response()->json(['data' => $doc], 201);
    }

    /** Delete a document attached to a request, only for admin/authorised users. */
    public function deleteDocument(Request $request, LeaveRequest $leaveRequest, $document): JsonResponse
    {
        // Scoped to this request's own documents, so a valid document id from
        // another request cannot be deleted through this URL.
        $doc = $leaveRequest->documents()->find($document);

        if (! $doc) {
            return response()->json(['message' => 'Nyaraka haipatikani'], 404);
        }

        $this->authorize('delete', $doc);

        $fileRef = $doc->file_ref;

        $doc->delete();

        // Remove the stored file too. A metadata row deleted while the blob
        // survives on disk is an orphaned copy of someone's medical record.
        // The disk is named explicitly because attachDocument() hardcodes
        // 'local'; reading it back from config('filesystems.default') silently
        // targeted a different root whenever FILESYSTEM_DISK was overridden,
        // leaving the blob behind.
        if ($fileRef) {
            Storage::disk('local')->delete($fileRef);
        }

        $this->audit->append('leave_request', (string) $leaveRequest->id, 'document.delete', $request->user()->id, [
            'document_id' => (string) $doc->id,
            'document_type' => $doc->document_type,
            'file_ref' => $fileRef,
        ]);

        return response()->json(['data' => ['id' => $doc->id, 'deleted' => true]], 200);
    }

    /**
     * Documents attached to a request that the caller may see.
     *
     * Filtering uses Gate::allows rather than $this->authorize(): authorize()
     * throws on the first denial, which turned one restricted medical document
     * into a 403 for the whole list. The per-document decision stays with
     * LeaveDocumentPolicy.
     */
    public function documents(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->authorize('view', $leaveRequest);

        $visible = $leaveRequest->documents()
            ->get()
            ->filter(fn ($doc) => Gate::allows('view', $doc))
            ->values();

        return response()->json(['data' => $visible]);
    }

    /** A single document. Denies with 403 rather than hiding behind a 404. */
    public function showDocument(Request $request, LeaveRequest $leaveRequest, $document): JsonResponse
    {
        $this->authorize('view', $leaveRequest);

        $doc = $leaveRequest->documents()->find($document);

        if (! $doc) {
            return response()->json(['message' => 'Nyaraka haipatikani'], 404);
        }

        $this->authorize('view', $doc);

        return response()->json(['data' => $doc]);
    }

    /**
     * Stream the stored file itself, under exactly the same authorisation as the
     * metadata read.
     *
     * showDocument() returns the row only, which means there was no route that
     * could actually hand somebody their medical certificate back - the UI could
     * list a document and then never open it. Both paths run view on the request
     * and view on the document, so a caller who cannot see the metadata cannot
     * reach the bytes either; the medical-code gate is unchanged.
     */
    public function downloadDocument(Request $request, LeaveRequest $leaveRequest, $document)
    {
        $this->authorize('view', $leaveRequest);

        $doc = $leaveRequest->documents()->find($document);
        if (! $doc) {
            return response()->json(['message' => 'Nyaraka haipatikani'], 404);
        }

        $this->authorize('view', $doc);

        if (! $doc->file_ref || ! Storage::disk('local')->exists($doc->file_ref)) {
            return response()->json(['message' => 'Faili ya nyaraka haipo kwenye hifadhi'], 404);
        }

        $this->audit->append('leave_request', (string) $leaveRequest->id, 'document.download', $request->user()->id, [
            'document_id' => (string) $doc->id,
            'document_type' => $doc->document_type,
        ]);

        return Storage::disk('local')->download($doc->file_ref, $doc->name);
    }

    /** Upcoming/active approvals pending on the authenticated employee. */
    public function myInbox(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;

        // The inbox is assignment-derived on purpose: workflow steps can land
        // on a head outside their record scope (a parent department inherits
        // child-department steps; an unscoped holder matches any requester).
        // Each row therefore carries an honest out_of_scope flag so the UI can
        // say "assigned to you, but this request is outside your department/
        // zone" instead of silently disagreeing with the scope-filtered list.
        $scopeService = resolve(AccessScopeService::class);
        $scope = $scopeService->forUser($request->user(), AccessScopeService::REQUESTS);

        // Assigned (single-approver) rows: the assignment is owned by this user.
        $assignedRows = WorkflowAssignment::with(['request.employee', 'request.leaveType', 'step'])
            ->where('assigned_employee_id', $employee?->id)
            ->where('status', 'pending')
            ->whereHas('request', fn ($q) => $q->where('current_owner_id', $employee?->id))
            ->orderBy('due_at')
            ->get();

        // Shared-queue rows: the step uses shared_queue and this user is an
        // eligible holder of the role within scope, and the step has not yet
        // been actioned.
        $sharedRows = WorkflowAssignment::with(['request.employee', 'request.leaveType', 'step'])
            ->whereNull('assigned_employee_id')
            ->where('status', 'pending')
            ->whereHas('step', fn ($q) => $q->where('assignment_mode', 'shared_queue'))
            ->orderBy('due_at')
            ->get()
            ->filter(function ($wa) use ($employee) {
                if (! $employee || ! $wa->step) {
                    return false;
                }
                // Must be the current pending step for the request.
                $head = WorkflowAssignment::where('request_id', $wa->request_id)
                    ->whereIn('status', ['pending', 'queued'])
                    ->orderBy('id')
                    ->first();
                if (! $head || $head->id !== $wa->id) {
                    return false;
                }
                $resolver = app(\App\Services\WorkflowResolver::class);
                $holders = $resolver->eligibleHolders($wa->request->employee, $wa->assigned_role_id, $wa->step->scope_type ?? 'requester_department');
                return $holders->contains('id', $employee->id);
            });

        $rows = $assignedRows->concat($sharedRows)->sortBy('due_at')->values()
            ->map(function ($wa) use ($scope, $scopeService, $employee) {
                $requester = $wa->request?->employee;

                return [
                    'assignment_id' => $wa->id,
                    'request_ref' => $wa->request?->ref,
                    'employee' => $requester?->full_name,
                    'employee_id' => $requester?->id,
                    'employee_initials' => $requester?->avatar_initials,
                    'employee_avatar_url' => $requester?->avatar_url,
                    'leave_type' => $wa->request?->leaveType?->code,
                    'days' => $wa->request?->days,
                    'start_date' => $wa->request?->start_date?->toDateString(),
                    'due_at' => $wa->due_at?->toDateTimeString(),
                    'role' => $wa->assigned_role_id,
                    // Own requests are never "out of scope"; everyone else is
                    // measured against the caller's zone/department grants.
                    'out_of_scope' => $requester !== null
                        && $requester->id !== $employee?->id
                        && ! $scopeService->coversEmployee($scope, $requester),
                ];
            });

        return response()->json(['data' => $rows]);
    }

    protected function chain(LeaveRequest $request): array
    {
        return $this->resolver->resolveWorkflow($request);
    }

    /**
     * Documents the caller may see, in the compact shape the UI consumes.
     *
     * The relation is queried rather than loaded so callers that later
     * serialise the request do not get raw file_ref paths from an eager-loaded
     * relation. The policy still makes the per-document call: an uploader
     * always sees their own file, medical records need the extra code, and
     * everyone else needs `view` on the request.
     */
    protected function visibleDocuments(LeaveRequest $request): array
    {
        return $request->documents()
            ->get()
            ->filter(function ($doc) use ($request) {
                $doc->setRelation('request', $request);

                return Gate::allows('view', $doc);
            })
            ->map(fn ($doc) => [
                'id' => $doc->id,
                'request_id' => $doc->request_id,
                'document_type' => $doc->document_type,
                'name' => $doc->name,
                'size' => $doc->size,
                'uploaded_by_user_id' => $doc->uploaded_by_user_id,
                'uploaded_at' => $doc->uploaded_at?->toDateTimeString(),
            ])
            ->values()
            ->all();
    }

    /**
     * The requester's org snapshot for the letters. The letter must show the
     * right person, position and organisation even when the viewer's employee
     * list is scoped (an approver outside the requester's department cannot
     * resolve them client-side). Department, division and unit are all
     * Department rows; the letter falls back to whichever one is set.
     */
    protected function employeeOrg(?Employee $employee): ?array
    {
        if (! $employee) {
            return null;
        }

        return [
            'name' => $employee->full_name,
            'title' => $employee->position?->title,
            'department' => $employee->department?->name,
            'division' => $employee->division?->name,
            'unit' => $employee->unit?->name,
            'zone' => $employee->zone?->name,
            'department_id' => $employee->department_id,
            'division_id' => $employee->division_id,
            'unit_id' => $employee->unit_id,
            'zone_id' => $employee->zone_id,
        ];
    }

    protected function resource(LeaveRequest $request): array
    {
        $assignments = $request->assignments()->with(['assignee', 'step.approvalRole'])->get();

        // Latest decision per assignment so the chain UI can show why the
        // previous approver approved / returned / rejected. One query, grouped.
        $latestActions = ApprovalAction::whereIn('assignment_id', $assignments->pluck('id'))
            ->orderByDesc('id')
            ->get()
            ->groupBy('assignment_id')
            ->map(fn ($rows) => $rows->first());

        // The requester may read the reason behind a rejection or a return -
        // that is the whole point of sending it back - but not the running
        // commentary approvers leave on approvals. Filter here rather than in
        // the browser so the text never leaves the server.
        $viewerEmployeeId = auth()->user()?->employee?->id;
        $isRequester = $viewerEmployeeId !== null && $request->employee_id === $viewerEmployeeId;

        return [
            ...$request->only('id', 'ref', 'reference_number', 'employee_id', 'leave_type_id', 'leave_reason_id', 'leave_reason_name', 'destination_country', 'policy_id', 'start_date', 'end_date', 'days', 'approved_days', 'request_body', 'letter_body', 'letter_issued_at', 'is_paid', 'paid_marked_at', 'payment_note', 'reason', 'status', 'current_owner_id', 'submitted_at', 'decided_at', 'is_half_day', 'is_emergency_exception', 'exception_reason'),
            'employee' => $request->employee ? $request->employee->avatarSummary() : null,
            'employee_org' => $this->employeeOrg($request->employee),
            'paid_marked_by_name' => $request->paidMarker?->full_name,
            'leave_type' => $request->leaveType?->only('code', 'name'),
            'documents' => $this->visibleDocuments($request),
            'assignments' => $assignments->map(function ($a) use ($latestActions, $isRequester) {
                $action = $latestActions->get($a->id);
                $decision = $action?->decision;
                $revealComment = ! $isRequester || in_array($decision, ['rejected', 'returned'], true);

                return [
                    'id' => $a->id,
                    'step_id' => $a->step_id,
                    'role' => $a->assigned_role_id,
                    // Catalog display name (e.g. "HR Reviewer") when the step was
                    // built against an approval role. Fall back to the stored role
                    // id for legacy assignments so old clients keep working.
                    'role_label' => $a->step?->approvalRole?->name ?? $a->assigned_role_id,
                    'assignee_id' => $a->assigned_employee_id,
                    'assignee_name' => $a->assignee?->full_name,
                    'assignee_initials' => $a->assignee?->avatar_initials,
                    'via' => $a->delegated_from_employee_id !== null ? 'delegation' : 'standing',
                    'delegated_from_id' => $a->delegated_from_employee_id,
                    'status' => $a->status,
                    'due_at' => $a->due_at?->toDateTimeString(),
                    'decided_at' => $a->decided_at?->toDateTimeString(),
                    // Why the step was decided (latest recorded action), so the
                    // current approver can read the reasoning of those before.
                    'decision' => $decision,
                    'decision_comment' => $revealComment ? $action?->comments : null,
                ];
            })->values(),
        ];
    }
}
