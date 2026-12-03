<?php

namespace App\Services;

use App\Models\LeaveDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Database copy of uploaded files. The private disk stays the primary store;
 * the copy restores a file that a redeployment wiped from it.
 */
class DocumentContentStore
{
    private const TABLE = 'leave_document_contents';

    /** Copy the file from disk into the database, once. */
    public function keep(LeaveDocument $document): void
    {
        try {
            if (! $document->file_ref || $this->has($document) || ! Storage::disk('local')->exists($document->file_ref)) {
                return;
            }

            DB::table(self::TABLE)->insert([
                'leave_document_id' => $document->id,
                'content' => base64_encode((string) Storage::disk('local')->get($document->file_ref)),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** True when the file is on disk, restoring it from the database if needed. */
    public function ensureOnDisk(LeaveDocument $document): bool
    {
        if (! $document->file_ref) {
            return false;
        }

        if (Storage::disk('local')->exists($document->file_ref)) {
            $this->keep($document);

            return true;
        }

        $content = DB::table(self::TABLE)->where('leave_document_id', $document->id)->value('content');

        return $content !== null && Storage::disk('local')->put($document->file_ref, base64_decode($content));
    }

    public function has(LeaveDocument $document): bool
    {
        return DB::table(self::TABLE)->where('leave_document_id', $document->id)->exists();
    }

    public function forget(LeaveDocument $document): void
    {
        DB::table(self::TABLE)->where('leave_document_id', $document->id)->delete();
    }
}
