<?php

use App\Models\ReportExport;
use Illuminate\Support\Facades\Storage;

it('exports the individual leave rows as CSV and streams the file to the requester', function () {
    $h = ['Authorization' => 'Bearer '.apiLogin('u1')];

    $export = $this->postJson('/api/reports/exports', [
        'report_type' => ReportExport::TYPE_LEAVE_REQUESTS,
        'format' => 'csv',
    ], $h)->assertStatus(201)->json('data');

    expect($export['status'])->toBe('completed')
        ->and($export['row_count'])->toBeGreaterThanOrEqual(0);

    $response = $this->get("/api/reports/exports/{$export['id']}/download", $h)->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/csv');
    $csv = $response->streamedContent();
    expect(str_starts_with($csv, chr(0xEF).chr(0xBB).chr(0xBF)))->toBeTrue()
        ->and($csv)->toContain('"Reference"')->toContain('"Employee"')
        ->and($csv)->not->toContain('@dpp.go.tz')
        ->and($csv)->not->toContain('payroll_no');
});

it('produces a real PDF document for PDF exports, not HTML', function () {
    $h = ['Authorization' => 'Bearer '.apiLogin('u1')];

    $export = $this->postJson('/api/reports/exports', [
        'report_type' => ReportExport::TYPE_LEAVE_REQUESTS,
        'format' => 'pdf',
    ], $h)->assertStatus(201)->json('data');

    expect($export['status'])->toBe('completed');

    $bytes = Storage::disk('local')->get("exports/leave_requests_{$export['id']}.pdf");
    expect(substr($bytes, 0, 5))->toBe('%PDF-');

    $this->get("/api/reports/exports/{$export['id']}/download", $h)->assertOk();
});

it('refuses a download without a bearer token', function () {
    $h = ['Authorization' => 'Bearer '.apiLogin('u1')];

    $export = $this->postJson('/api/reports/exports', [
        'report_type' => ReportExport::TYPE_LEAVE_REQUESTS,
        'format' => 'csv',
    ], $h)->assertStatus(201)->json('data');

    $this->getJson("/api/reports/exports/{$export['id']}/download")->assertUnauthorized();
});


it('produces a real Excel workbook with the title block and readable headers', function () {
    $h = ['Authorization' => 'Bearer '.apiLogin('u1')];

    $export = $this->postJson('/api/reports/exports', [
        'report_type' => ReportExport::TYPE_LEAVE_REQUESTS,
        'format' => 'xlsx',
    ], $h)->assertStatus(201)->json('data');

    expect($export['status'])->toBe('completed')->and($export['format'])->toBe('xlsx');

    $bytes = Storage::disk('local')->get("exports/leave_requests_{$export['id']}.xlsx");
    expect(substr($bytes, 0, 2))->toBe('PK');

    $tmp = tempnam(sys_get_temp_dir(), 'x');
    file_put_contents($tmp, $bytes);
    $zip = new ZipArchive;
    expect($zip->open($tmp))->toBeTrue();
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    @unlink($tmp);

    expect($sheet)->toContain('Leave Requests Report')->toContain('Reference')->toContain('<pane')
        ->and(simplexml_load_string($sheet))->not->toBeFalse();

    $response = $this->get("/api/reports/exports/{$export['id']}/download", $h)->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('spreadsheetml');
    expect($response->headers->get('Content-Disposition'))->toContain('leave-requests_all-dates.xlsx');
});

it('applies the status filter to the leave requests export', function () {
    $h = ['Authorization' => 'Bearer '.apiLogin('u1')];
    $rejected = \App\Models\LeaveRequest::where('status', 'rejected')->count();

    $export = $this->postJson('/api/reports/exports', [
        'report_type' => ReportExport::TYPE_LEAVE_REQUESTS,
        'format' => 'csv',
        'filters' => ['status' => 'rejected'],
    ], $h)->assertStatus(201)->json('data');

    expect($export['row_count'])->toBe($rejected);
});

it('neutralises spreadsheet formulas in text cells', function () {
    expect(\App\Support\SimpleXlsx::safe('=HYPERLINK("x")'))->toBe("'=HYPERLINK(\"x\")")
        ->and(\App\Support\SimpleXlsx::safe('Normal'))->toBe('Normal');
});
