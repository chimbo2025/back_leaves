<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\ReportExport;
use App\Models\User;
use App\Models\Zone;
use App\Support\SimpleXlsx;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Report export service (Phase 7).
 *
 * Handles the full lifecycle of a report export:
 * - Create export record with filters and scope snapshot
 * - Generate CSV/PDF content
 * - Store in private storage
 * - Stream stored files to authorized users
 * - Handle expiry, cancellation, and cleanup
 * - Audit events
 */
class ReportExportService
{
    public const EXPORT_TTL_DAYS = 7;

    public const CHUNK_SIZE = 1000;

    public function __construct(
        protected ReportQueryService $queries,
        protected ReportFilterService $filters,
        protected LeaveDocumentRenderer $renderer,
        protected SecureDocumentService $secure,
        protected AuditService $audit,
    ) {}

    // ============================================================
    // Public API
    // ============================================================

    /**
     * Create and queue a new report export.
     */
    public function create(
        Employee $requester,
        string $reportType,
        string $format,
        array $filters,
        ?User $user = null,
    ): ReportExport {
        $scopeSnapshot = $this->captureScope($requester);

        $export = ReportExport::create([
            'report_type' => $reportType,
            'requested_by' => $requester->id,
            'filters_json' => $filters,
            'scope_snapshot_json' => $scopeSnapshot,
            'format' => $format,
            'status' => ReportExport::STATUS_QUEUED,
            'file_disk' => 'local',
            'expires_at' => now()->addDays(self::EXPORT_TTL_DAYS),
        ]);

        if (app()->runningUnitTests()) {
            $this->generate($export);
        } else {
            $this->generate($export);
        }

        return $export;
    }

    /**
     * Generate the export file (called by queue worker or synchronously in tests).
     */
    public function generate(ReportExport $export): void
    {
        $export->update([
            'status' => ReportExport::STATUS_PROCESSING,
            'generated_at' => now(),
        ]);

        // audit_logs.actor_user_id references users.id, while requested_by is
        // an employee id — passing it straight through broke every export
        // with an FK violation. Resolve the login id once for both branches.
        $actorUserId = Employee::where('id', $export->requested_by)->value('user_id');

        try {
            $data = $this->fetchData($export);
            $filePath = $this->writeFile($export, $data);
            $fileHash = hash_file('sha256', storage_path('app/private/'.$filePath));

            $export->update([
                'status' => ReportExport::STATUS_COMPLETED,
                'file_path' => $filePath,
                'file_hash' => $fileHash,
                'row_count' => count($data),
                'column_count' => $data ? count($data[0]) : 0,
            ]);

            $this->audit->append('report_export', (string) $export->id, 'export.completed', $actorUserId, [
                'report_type' => $export->report_type,
                'format' => $export->format,
                'row_count' => $export->row_count,
                'file_hash' => $fileHash,
            ]);
        } catch (\Throwable $e) {
            $export->update([
                'status' => ReportExport::STATUS_FAILED,
                'failure_reason' => $e->getMessage(),
            ]);

            $this->audit->append('report_export', (string) $export->id, 'export.failed', $actorUserId, [
                'report_type' => $export->report_type,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Authorize and audit a download, then return the stored file so the
     * controller can stream it. The local disk cannot mint temporary URLs, and
     * streaming keeps the bearer-token auth on the request.
     *
     * @return array{disk:string,path:string,name:string,mime:string}
     */
    public function download(ReportExport $export, Employee $downloader): array
    {
        if (! $export->isDownloadable()) {
            throw ValidationException::withMessages([
                'export' => 'This export is not available for download.',
            ]);
        }

        $this->authorizeDownload($downloader, $export);

        $this->audit->append('report_export', (string) $export->id, 'export.downloaded', $downloader->user_id, [
            'report_type' => $export->report_type,
            'format' => $export->format,
        ]);

        return [
            'disk' => $export->file_disk,
            'path' => $export->file_path,
            'name' => $this->downloadName($export),
            'mime' => match ($export->format) {
                ReportExport::FORMAT_PDF => 'application/pdf',
                ReportExport::FORMAT_XLSX => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                default => 'text/csv; charset=UTF-8',
            },
        ];
    }

    /**
     * Cancel a pending/processing export.
     */
    public function cancel(ReportExport $export, Employee $canceller): ReportExport
    {
        if ($export->isTerminal()) {
            return $export->fresh();
        }

        $export->update([
            'status' => ReportExport::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ]);

        if ($export->file_path && Storage::disk($export->file_disk)->exists($export->file_path)) {
            Storage::disk($export->file_disk)->delete($export->file_path);
            $export->update(['file_path' => null, 'file_hash' => null]);
        }

        $this->audit->append('report_export', (string) $export->id, 'export.cancelled', $canceller->user_id, [
            'report_type' => $export->report_type,
        ]);

        return $export->fresh();
    }

    /**
     * Expire old exports (scheduled job).
     */
    public function expireOld(): int
    {
        $expired = ReportExport::where('status', ReportExport::STATUS_COMPLETED)
            ->where('expires_at', '<', now())
            ->get();

        $count = 0;
        foreach ($expired as $export) {
            $export->update([
                'status' => ReportExport::STATUS_EXPIRED,
            ]);

            if ($export->file_path && Storage::disk($export->file_disk)->exists($export->file_path)) {
                Storage::disk($export->file_disk)->delete($export->file_path);
                $export->update(['file_path' => null, 'file_hash' => null]);
            }

            $this->audit->append('report_export', (string) $export->id, 'export.expired', null, [
                'report_type' => $export->report_type,
            ]);

            $count++;
        }

        return $count;
    }

    // ============================================================
    // Internal
    // ============================================================

    /** Relations each dataset needs so names (department, zone) can be printed. */
    protected const EAGER = [
        ReportExport::TYPE_LEAVE_REQUESTS => ['employee.department', 'employee.zone'],
        ReportExport::TYPE_EMPLOYEE_HISTORY => ['employee.department', 'employee.zone'],
        ReportExport::TYPE_LEAVE_PLANS => ['employee.department', 'employee.zone'],
        ReportExport::TYPE_PAYMENTS => ['employee.department'],
    ];

    protected function fetchData(ReportExport $export): array
    {
        $user = User::whereHas('employee', fn ($q) => $q->where('id', $export->requested_by))->firstOrFail();
        $filters = $export->filters_json ?? [];

        $filters = app(ReportFilterService::class)->normalise($export->report_type, $filters);

        if ($export->report_type === ReportExport::TYPE_BALANCE) {
            return $this->queries->getBalanceData($user, $filters);
        }

        $builder = match ($export->report_type) {
            ReportExport::TYPE_LEAVE_REQUESTS => $this->queries->leaveRequests($user, $filters),
            ReportExport::TYPE_EMPLOYEE_HISTORY => $this->queries->employeeHistory($user, $filters),
            ReportExport::TYPE_LEAVE_PLANS => $this->queries->leavePlans($user, $filters),
            ReportExport::TYPE_WAIVERS => $this->queries->waivers($user, $filters),
            ReportExport::TYPE_RETURNS => $this->queries->returns($user, $filters),
            ReportExport::TYPE_PAYMENTS => $this->queries->payments($user, $filters),
            ReportExport::TYPE_POLICIES => $this->queries->policies($user, $filters),
            ReportExport::TYPE_APPROVAL_PERFORMANCE => $this->queries->approvalPerformance($user, $filters),
            ReportExport::TYPE_DOCUMENTS => $this->queries->documents($user, $filters),
            ReportExport::TYPE_AUDIT => $this->queries->audit($user, $filters),
            default => throw ValidationException::withMessages([
                'report_type' => "Unknown report type: {$export->report_type}",
            ]),
        };

        if (isset(self::EAGER[$export->report_type])) {
            $builder->with(self::EAGER[$export->report_type]);
        }

        return $builder->get()->toArray();
    }

    protected function writeFile(ReportExport $export, array $data): string
    {
        $table = app(ReportExportLayout::class)->build($export->report_type, $data);
        $meta = $this->meta($export, $table['title'], count($table['rows']));

        $fileName = "exports/{$export->report_type}_{$export->id}.{$export->format}";
        $content = match ($export->format) {
            ReportExport::FORMAT_CSV => $this->toCsv($table),
            ReportExport::FORMAT_XLSX => SimpleXlsx::build(
                $table['title'],
                $this->metaLines($meta),
                $table['columns'],
                $table['rows'],
                $table['totals'],
            ),
            default => $this->toPdf($table, $meta),
        };

        Storage::disk('local')->put($fileName, $content);

        return $fileName;
    }

    /**
     * Context printed on the PDF and the Excel sheet: period, filters in words,
     * who generated it and when.
     *
     * @return array{title:string,period:string,filters:string,by:string,at:string,rows:int}
     */
    protected function meta(ReportExport $export, string $title, int $rows): array
    {
        $f = $export->filters_json ?? [];
        $day = fn ($d) => $d ? Carbon::parse($d)->format('d M Y') : null;
        $from = $day($f['date_from'] ?? null);
        $to = $day($f['date_to'] ?? null);

        $parts = array_filter([
            ! empty($f['zone_id']) ? 'Zone: '.(Zone::find($f['zone_id'])?->name ?? $f['zone_id']) : null,
            ! empty($f['department_id']) ? 'Department: '.(Department::find($f['department_id'])?->name ?? $f['department_id']) : null,
            ! empty($f['leave_type_id']) ? 'Leave type: '.(LeaveType::find($f['leave_type_id'])?->name ?? $f['leave_type_id']) : null,
            ! empty($f['employee_id']) ? 'Employee: '.(Employee::find($f['employee_id'])?->full_name ?? $f['employee_id']) : null,
            ! empty($f['status']) ? 'Status: '.ucfirst(str_replace('_', ' ', (string) $f['status'])) : null,
        ]);

        return [
            'title' => $title,
            'period' => $from || $to ? ($from ?? 'start').' → '.($to ?? 'latest') : 'All dates',
            'filters' => $parts === [] ? 'No other filters' : implode(' · ', $parts),
            'by' => Employee::find($export->requested_by)?->full_name ?? '',
            'at' => now()->format('d M Y H:i'),
            'rows' => $rows,
        ];
    }

    /** @return array<int,string> */
    protected function metaLines(array $meta): array
    {
        return [
            'Office of the Director of Public Prosecutions — Zanzibar',
            'Period: '.$meta['period'].' · '.$meta['filters'],
            'Generated '.$meta['at'].($meta['by'] !== '' ? ' by '.$meta['by'] : '').' · '.$meta['rows'].' row'.($meta['rows'] === 1 ? '' : 's'),
        ];
    }

    /** Excel-friendly CSV: UTF-8 with a byte-order mark, readable headings, formula-safe cells. */
    protected function toCsv(array $table): string
    {
        $quote = fn (string $v) => '"'.str_replace('"', '""', $v).'"';

        $lines = [implode(',', array_map(fn ($c) => $quote($c['label']), $table['columns']))];
        foreach ($table['rows'] as $row) {
            $cells = [];
            foreach ($table['columns'] as $i => $col) {
                $v = $row[$i] ?? null;
                if ($v === null || $v === '') {
                    $cells[] = '';
                } elseif (in_array($col['type'], ['number', 'money'], true) && is_numeric($v)) {
                    $cells[] = (string) $v;
                } else {
                    $cells[] = $quote(SimpleXlsx::safe((string) $v));
                }
            }
            $lines[] = implode(',', $cells);
        }

        return "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n";
    }

    protected function toPdf(array $table, array $meta): string
    {
        if (! class_exists(Dompdf::class)) {
            throw new \RuntimeException('PDF export requires the dompdf library.');
        }

        $pdf = new Dompdf(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false]);
        $pdf->loadHtml($this->reportHtml($table, $meta));
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();

        // Page numbers and the confidentiality line on every page.
        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $w = $canvas->get_width();
        $h = $canvas->get_height();
        $grey = [0.29, 0.35, 0.4];
        $canvas->page_text(34, $h - 26, 'DPP Zanzibar — Leave Management System · Confidential: contains staff leave records', $font, 7, $grey);
        $canvas->page_text($w - 90, $h - 26, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 7, $grey);

        return $pdf->output();
    }

    /** A4 landscape report: letterhead, context block, table, totals. */
    protected function reportHtml(array $table, array $meta): string
    {
        $esc = fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // JPEG, so the seal embeds even on servers without the GD extension.
        $logoFile = resource_path('report-assets/smz.jpg');
        $logo = is_file($logoFile) ? '<img class="seal" src="data:image/jpeg;base64,'.base64_encode((string) file_get_contents($logoFile)).'">' : '';

        $weights = array_map(fn ($c) => $c['width'], $table['columns']);
        $sum = max(1, array_sum($weights));
        $cols = implode('', array_map(fn ($w) => '<col style="width:'.round($w / $sum * 100, 2).'%">', $weights));

        $head = implode('', array_map(function ($c) use ($esc) {
            $right = in_array($c['type'], ['number', 'money'], true) ? ' class="r"' : '';

            return '<th'.$right.'>'.$esc($c['label']).'</th>';
        }, $table['columns']));

        $body = '';
        foreach ($table['rows'] as $row) {
            $cells = '';
            foreach ($table['columns'] as $i => $c) {
                $right = in_array($c['type'], ['number', 'money'], true) ? ' class="r"' : '';
                $cells .= '<td'.$right.'>'.$esc($this->pdfValue($c['type'], $row[$i] ?? null)).'</td>';
            }
            $body .= '<tr>'.$cells.'</tr>';
        }
        if ($body === '') {
            $body = '<tr><td colspan="'.count($table['columns']).'" class="empty">No records match these filters.</td></tr>';
        } elseif ($table['totals'] !== []) {
            $cells = '';
            foreach ($table['columns'] as $i => $c) {
                if ($i === 0) {
                    $cells .= '<td class="total">Total</td>';
                } elseif (isset($table['totals'][$i])) {
                    $cells .= '<td class="total r">'.$esc($this->pdfValue($c['type'], $table['totals'][$i])).'</td>';
                } else {
                    $cells .= '<td class="total"></td>';
                }
            }
            $body .= '<tr>'.$cells.'</tr>';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><style>'
            .'@page{margin:16mm 12mm 18mm;} body{font-family:DejaVu Sans,sans-serif;font-size:7.5px;color:#14202B;}'
            .'.lh{text-align:center;margin-bottom:6px;} .seal{height:58px;margin-bottom:3px;}'
            .'.gov{font-size:9.5px;font-weight:bold;letter-spacing:.06em;text-transform:uppercase;}'
            .'.office{font-size:13px;font-weight:bold;letter-spacing:.04em;text-transform:uppercase;color:#0F5C54;margin-top:1px;}'
            .'.contact{width:100%;margin-top:6px;font-size:7.5px;color:#4A5A66;border-collapse:collapse;} .contact td{padding:0;vertical-align:top;}'
            .'.rule{border-top:2px solid #0F5C54;margin:6px 0 8px;}'
            .'h1{font-size:14px;margin:0 0 4px;color:#14202B;} .meta{color:#4A5A66;margin-bottom:8px;line-height:1.55;font-size:8px;}'
            .'table.data{width:100%;border-collapse:collapse;table-layout:fixed;}'
            .'table.data th{background:#0F5C54;color:#fff;text-align:left;padding:4px;border:1px solid #0F5C54;font-size:7.5px;}'
            .'table.data td{padding:3px 4px;border:1px solid #C9D2D8;vertical-align:top;word-wrap:break-word;} table.data tr:nth-child(even) td{background:#F5F8F9;}'
            .'.r{text-align:right;} td.total{background:#EDF1F3 !important;font-weight:bold;} td.empty{padding:14px;text-align:center;color:#4A5A66;}'
            .'tr{page-break-inside:avoid;} thead{display:table-header-group;}'
            .'</style></head><body>'
            .'<div class="lh">'.$logo
            .'<div class="gov">Serikali ya Mapinduzi ya Zanzibar</div>'
            .'<div class="office">Afisi ya Mkurugenzi wa Mashtaka</div></div>'
            .'<table class="contact"><tr><td>S.L.P 1327, MIEMBENI - ZANZIBAR<br>Barua Pepe: dppznz@dppznz.go.tz</td>'
            .'<td style="text-align:right">Simu: +255-24-2233567<br>Nukushi: +255-24-2233564<br>Tovuti: www.dppznz.go.tz</td></tr></table>'
            .'<div class="rule"></div>'
            .'<h1>'.$esc($meta['title']).'</h1>'
            .'<div class="meta"><b>Period:</b> '.$esc($meta['period']).' &nbsp;·&nbsp; '.$esc($meta['filters']).'<br>'
            .'<b>Generated:</b> '.$esc($meta['at']).($meta['by'] !== '' ? ' by '.$esc($meta['by']) : '').' &nbsp;·&nbsp; '
            .$meta['rows'].' row'.($meta['rows'] === 1 ? '' : 's').'</div>'
            .'<table class="data"><colgroup>'.$cols.'</colgroup><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table>'
            .'</body></html>';
    }

    protected function pdfValue(string $type, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return match ($type) {
            'date' => Carbon::parse((string) $value)->format('d M Y'),
            'datetime' => Carbon::parse((string) $value)->format('d M Y H:i'),
            'number' => is_numeric($value) ? rtrim(rtrim(number_format((float) $value, 1, '.', ','), '0'), '.') : (string) $value,
            'money' => is_numeric($value) ? number_format((float) $value, 0, '.', ',') : (string) $value,
            default => (string) $value,
        };
    }

    /** e.g. leave-requests_2026-01-01_to_2026-12-31.xlsx */
    protected function downloadName(ReportExport $export): string
    {
        $f = $export->filters_json ?? [];
        $slug = str_replace('_', '-', $export->report_type);
        $range = ! empty($f['date_from']) || ! empty($f['date_to'])
            ? ($f['date_from'] ?? 'start').'_to_'.($f['date_to'] ?? 'latest')
            : 'all-dates';

        return "{$slug}_{$range}.{$export->format}";
    }

    protected function captureScope(Employee $requester): array
    {
        // The link lives on employees.user_id, not on users (there is no
        // users.employee_id column); an employee without a login snapshots
        // as own-records-only instead of failing the whole export.
        $user = User::whereHas('employee', fn ($q) => $q->where('id', $requester->id))->first();

        if ($user === null) {
            return [
                'can_view_all_zones' => false,
                'allowed_zone_ids' => [],
                'allowed_department_ids' => [],
                'own_records_only' => true,
            ];
        }

        $scope = app(AccessScopeService::class)->forUser(
            $user,
            AccessScopeService::REPORTS
        );

        return [
            'can_view_all_zones' => $scope->canViewAllZones,
            'allowed_zone_ids' => $scope->allowedZoneIds,
            'allowed_department_ids' => $scope->allowedDepartmentIds,
            'own_records_only' => $scope->ownRecordsOnly,
        ];
    }

    protected function authorizeDownload(Employee $downloader, ReportExport $export): void
    {
        $perm = app(PermissionService::class);

        if ($downloader->id === $export->requested_by) {
            return;
        }

        if (! $perm->can($downloader->user, 'reports', 'export')) {
            throw ValidationException::withMessages([
                'authorization' => 'You do not have permission to download this export.',
            ]);
        }

        $scope = app(AccessScopeService::class)->forUser($downloader->user, AccessScopeService::REPORTS);
        if ($scope->canViewAllZones) {
            return;
        }

        $requester = Employee::find($export->requested_by);
        if (! $requester) {
            throw ValidationException::withMessages([
                'authorization' => 'Cannot verify scope for this export.',
            ]);
        }

        if (! $scope->hasZoneScope()) {
            throw ValidationException::withMessages([
                'authorization' => 'You do not have scope to download exports for other employees.',
            ]);
        }

        if (! in_array($requester->zone_id, $scope->allowedZoneIds, true)
            && ! in_array($requester->department_id, $scope->allowedDepartmentIds, true)) {
            throw ValidationException::withMessages([
                'authorization' => 'This export is outside your authorised zone/department.',
            ]);
        }
    }
}
