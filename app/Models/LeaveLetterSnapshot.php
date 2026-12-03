<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request or response letter exactly as it stood when it was saved. */
class LeaveLetterSnapshot extends Model
{
    public const KIND_REQUEST = 'request';

    public const KIND_RESPONSE = 'response';

    protected $fillable = [
        'leave_request_id', 'kind', 'version', 'reference', 'status', 'data', 'content_hash', 'created_by_employee_id',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'version' => 'integer',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class, 'leave_request_id');
    }
}
