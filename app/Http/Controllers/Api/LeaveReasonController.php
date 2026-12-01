<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeaveReason;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\AuditService;
use App\Services\PermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Statutory reasons attached to a leave type (e.g. the reasons listed in
 * Kanuni 59 for Emergency Leave). They are runtime data: HR adds, edits and
 * deletes them from the Leave policies page as the regulations change.
 */
class LeaveReasonController extends Controller
{
    public function __construct(
        protected AuditService $audit,
        protected PermissionService $permissions,
    ) {}

    /**
     * Everyone reads the active reasons (the request form needs them). Policy
     * editors may also list inactive ones with ?all=1.
     */
    public function index(Request $request): JsonResponse
    {
        $query = LeaveReason::query()->orderBy('leave_type_id')->orderBy('id');

        if ($request->filled('leave_type_id')) {
            $query->where('leave_type_id', $request->input('leave_type_id'));
        }

        $includeInactive = $request->boolean('all')
            && $this->permissions->can($request->user(), 'policies', 'edit_policy');

        if (! $includeInactive) {
            $query->where('active', true);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $type = LeaveType::findOrFail($data['leave_type_id']);

        $reason = LeaveReason::create([
            ...$data,
            'code' => $this->nextCode($type),
        ]);

        $this->audit->append('leave_reason', (string) $reason->id, 'create', $request->user()->id, [
            'leave_type_id' => $reason->leave_type_id,
            'name' => $reason->name,
        ]);

        return response()->json(['data' => $reason], 201);
    }

    public function update(Request $request, LeaveReason $reason): JsonResponse
    {
        $data = $this->validated($request, partial: true);
        unset($data['leave_type_id']); // a reason never moves between leave types

        $reason->update($data);

        $this->audit->append('leave_reason', (string) $reason->id, 'update', $request->user()->id, [
            'leave_type_id' => $reason->leave_type_id,
            'name' => $reason->name,
            'active' => $reason->active,
        ]);

        return response()->json(['data' => $reason->refresh()]);
    }

    /**
     * Requests keep a snapshot of the reason name, so deleting a reason never
     * breaks history: the id is simply detached.
     */
    public function destroy(Request $request, LeaveReason $reason): JsonResponse
    {
        $detached = LeaveRequest::where('leave_reason_id', $reason->id)->update(['leave_reason_id' => null]);
        $id = (string) $reason->id;
        $name = $reason->name;
        $reason->delete();

        $this->audit->append('leave_reason', $id, 'delete', $request->user()->id, [
            'name' => $name,
            'detached_requests' => $detached,
        ]);

        return response()->json(['message' => 'Sababu imefutwa.', 'detached_requests' => $detached]);
    }

    /** @return array<string,mixed> */
    protected function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'leave_type_id' => [$required, 'string', Rule::exists('leave_types', 'id')],
            'name' => [$required, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'maximum_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'period_type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'requires_document' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
        ]);
    }

    protected function nextCode(LeaveType $type): string
    {
        $prefix = strtoupper((string) $type->code);
        $n = LeaveReason::where('leave_type_id', $type->id)->count() + 1;

        do {
            $code = $prefix.'-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
            $n++;
        } while (LeaveReason::where('code', $code)->exists());

        return $code;
    }
}
