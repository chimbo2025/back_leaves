<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\LeaveDocument;
use App\Models\LeaveLetterSnapshot;
use App\Models\LeaveRequest;
use App\Models\OfficialLeaveLetter;
use App\Models\User;
use App\Services\AccessScopeService;
use App\Services\LetterArchiveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Document management: every request letter, response letter and supporting
 * document on the requests the caller may view, as one history.
 */
class DocumentLibraryController extends Controller
{
    private const MAX_REQUESTS = 500;

    /** Letters of older requests saved per listing, so no single call stalls. */
    private const BACKFILL_PER_CALL = 25;

    public function __construct(
        protected AccessScopeService $scope,
        protected LetterArchiveService $archive,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $requests = $this->visibleRequests($request->user());
        $ids = $requests->keys()->all();

        $this->backfill($requests);

        $letters = LeaveLetterSnapshot::whereIn('leave_request_id', $ids)
            ->get(['id', 'leave_request_id', 'kind', 'version', 'reference', 'status', 'created_at'])
            ->map(fn (LeaveLetterSnapshot $s) => $this->row($requests[$s->leave_request_id], [
                'key' => 'letter-'.$s->id,
                'kind' => $s->kind.'_letter',
                'id' => $s->id,
                'name' => ($s->kind === LeaveLetterSnapshot::KIND_REQUEST ? 'Barua ya Ombi' : 'Barua ya Majibu')." v{$s->version} ({$s->reference})",
                'type' => $s->kind === LeaveLetterSnapshot::KIND_REQUEST ? 'Request letter' : 'Response letter',
                'status' => $s->status,
                'saved_at' => $s->created_at?->toIso8601String(),
            ]));

        $files = LeaveDocument::whereIn('request_id', $ids)->get()
            ->filter(function (LeaveDocument $d) use ($requests) {
                $d->setRelation('request', $requests[$d->request_id]);

                return Gate::allows('view', $d);
            });
        $uploaders = Employee::whereIn('user_id', $files->pluck('uploaded_by_user_id')->filter()->unique())
            ->pluck('full_name', 'user_id');

        $supporting = $files->map(fn (LeaveDocument $d) => $this->row($requests[$d->request_id], [
            'key' => 'file-'.$d->id,
            'kind' => 'supporting',
            'id' => $d->id,
            'name' => $d->name,
            'type' => $d->document_type === 'supporting' ? 'Supporting document' : $d->document_type,
            'size' => $d->size,
            'uploaded_by' => $uploaders->get($d->uploaded_by_user_id),
            'restricted' => (bool) preg_match('/medical|antenatal|birth/i', (string) $d->document_type),
            'saved_at' => $d->uploaded_at?->toIso8601String(),
        ]));

        // System-generated PDF copies (with QR verification) of approval letters.
        $official = OfficialLeaveLetter::whereIn('leave_request_id', $ids)->whereNull('revoked_at')->get()
            ->map(fn (OfficialLeaveLetter $l) => $this->row($requests[$l->leave_request_id], [
                'key' => 'pdf-'.$l->id,
                'kind' => 'official_pdf',
                'id' => $l->id,
                'name' => "Official PDF v{$l->document_version} ({$requests[$l->leave_request_id]->ref})",
                'type' => 'Official PDF',
                'saved_at' => $l->generated_at?->toIso8601String(),
            ]));

        return response()->json([
            'data' => $letters->concat($supporting)->concat($official)->sortByDesc('saved_at')->values(),
        ]);
    }

    public function letter(Request $request, LeaveLetterSnapshot $snapshot): JsonResponse
    {
        abort_unless($snapshot->request !== null, 404);
        $this->authorize('view', $snapshot->request);

        return response()->json(['data' => [
            'id' => $snapshot->id,
            'kind' => $snapshot->kind,
            'version' => $snapshot->version,
            'saved_at' => $snapshot->created_at?->toIso8601String(),
            ...$snapshot->data,
        ]]);
    }

    /** @return \Illuminate\Support\Collection<int, LeaveRequest> keyed by id */
    protected function visibleRequests(User $user)
    {
        $query = LeaveRequest::with(['employee']);
        $this->scope->applyLeaveRequestScope($query, $user);

        return $query->latest('id')->limit(self::MAX_REQUESTS)->get()
            ->filter(fn (LeaveRequest $r) => Gate::forUser($user)->allows('view', $r))
            // Someone else's draft is not part of the record yet.
            ->filter(fn (LeaveRequest $r) => $r->status !== 'draft' || $r->employee_id === $user->employee?->id)
            ->keyBy('id');
    }

    /** Save the letters of requests that predate the archive. */
    protected function backfill($requests): void
    {
        $saved = LeaveLetterSnapshot::whereIn('leave_request_id', $requests->keys())->pluck('leave_request_id')->unique()->flip();

        $requests->reject(fn (LeaveRequest $r) => $r->status === 'draft' || $saved->has($r->id))
            ->take(self::BACKFILL_PER_CALL)
            ->each(fn (LeaveRequest $r) => $this->archive->archiveQuietly($r));
    }

    protected function row(LeaveRequest $r, array $values): array
    {
        return array_merge([
            'request_id' => $r->id,
            'request_ref' => $r->ref,
            'employee_id' => $r->employee_id,
            'employee_name' => $r->employee?->full_name,
            'status' => $r->status,
            'size' => null,
            'uploaded_by' => null,
            'restricted' => false,
        ], $values);
    }
}
