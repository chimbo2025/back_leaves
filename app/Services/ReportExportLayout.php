<?php

namespace App\Services;

use App\Models\Department;
use App\Models\ReportExport;
use App\Models\Role;
use App\Models\Zone;
use Carbon\Carbon;
use Illuminate\Support\Arr;

/**
 * Turns the raw rows of a report dataset into the table people actually read:
 * a short list of readable columns, names instead of ids, and no personal or
 * free-text fields (emails, payroll numbers, reasons, comments, payloads).
 *
 * Column types: text, date, datetime, number, money, bool, status, role,
 * department, zone. Output writers format each type for their medium.
 */
class ReportExportLayout
{
    /** @var array<string,array<string,string>> */
    protected array $names = [];

    /**
     * @param  array<int,array<string,mixed>>  $rows
     * @return array{title:string,columns:array<int,array{label:string,type:string,width:int}>,rows:array<int,array<int,mixed>>,totals:array<int,float|int>}
     */
    public function build(string $type, array $rows): array
    {
        $def = $this->definition($type);
        $columns = array_map(fn ($c) => ['label' => $c[0], 'type' => $this->outputType($c[2]), 'width' => $c[3]], $def['columns']);

        $table = [];
        $totals = [];
        foreach ($rows as $row) {
            if ($row === []) {
                continue;
            }
            $line = [];
            foreach ($def['columns'] as $i => $c) {
                $value = $this->value($row, $c[1], $c[2]);
                $line[] = $value;
                if (! empty($c[4]) && is_numeric($value)) {
                    $totals[$i] = ($totals[$i] ?? 0) + (float) $value;
                }
            }
            $table[] = $line;
        }

        return ['title' => $def['title'], 'columns' => $columns, 'rows' => $table, 'totals' => $totals];
    }

    /** What the writers see: lookup-style types are plain text by then. */
    protected function outputType(string $type): string
    {
        return in_array($type, ['bool', 'status', 'role', 'department', 'zone'], true) ? 'text' : $type;
    }

    protected function value(array $row, string|\Closure $path, string $type): mixed
    {
        $raw = $path instanceof \Closure ? $path($row) : Arr::get($row, $path);

        if ($raw === null || $raw === '') {
            return null;
        }

        return match ($type) {
            'bool' => $raw ? 'Yes' : 'No',
            'status' => ucfirst(str_replace('_', ' ', (string) $raw)),
            'role' => $this->lookup('roles', (string) $raw),
            'department' => $this->lookup('departments', (string) $raw),
            'zone' => $this->lookup('zones', (string) $raw),
            'date' => $this->date($raw, false),
            'datetime' => $this->date($raw, true),
            'number', 'money' => is_numeric($raw) ? $raw + 0 : $raw,
            default => is_array($raw) ? null : (string) $raw,
        };
    }

    protected function date(mixed $raw, bool $withTime): ?string
    {
        try {
            $dt = Carbon::parse((string) $raw);
        } catch (\Throwable) {
            return null;
        }

        return $withTime ? $dt->format('Y-m-d H:i:s') : $dt->format('Y-m-d');
    }

    protected function lookup(string $table, string $id): string
    {
        $this->names[$table] ??= match ($table) {
            'roles' => Role::query()->pluck('name', 'id')->all(),
            'departments' => Department::query()->pluck('name', 'id')->all(),
            'zones' => Zone::query()->pluck('name', 'id')->all(),
        };

        return (string) ($this->names[$table][$id] ?? $id);
    }

    /** @return array{title:string,columns:array<int,array>} */
    protected function definition(string $type): array
    {
        // [label, path|closure, type, width, sum?]
        $leave = [
            ['Reference', 'ref', 'text', 15],
            ['Employee', 'employee.full_name', 'text', 24],
            ['Department', 'employee.department.name', 'text', 22],
            ['Zone', 'employee.zone.name', 'text', 14],
            ['Leave type', 'leave_type.name', 'text', 18],
            ['Reason', 'leave_reason_name', 'text', 22],
            ['Start', 'start_date', 'date', 13],
            ['End', 'end_date', 'date', 13],
            ['Days requested', 'days', 'number', 11, true],
            ['Days approved', 'approved_days', 'number', 11, true],
            ['Paid', 'is_paid', 'bool', 8],
            ['Status', 'status', 'status', 16],
            ['Decided', 'decided_at', 'date', 13],
            ['Letter ref.', 'reference_number', 'text', 18],
        ];

        return match ($type) {
            ReportExport::TYPE_LEAVE_REQUESTS => ['title' => 'Leave Requests Report', 'columns' => $leave],
            ReportExport::TYPE_EMPLOYEE_HISTORY => ['title' => 'Employee Leave History Report', 'columns' => $leave],
            ReportExport::TYPE_LEAVE_PLANS => ['title' => 'Leave Plans Report', 'columns' => [
                ['Employee', 'employee.full_name', 'text', 24],
                ['Department', 'employee.department.name', 'text', 22],
                ['Zone', 'employee.zone.name', 'text', 14],
                ['Leave type', 'leave_type.name', 'text', 18],
                ['Cycle start', 'cycle_start', 'date', 13],
                ['Cycle end', 'cycle_end', 'date', 13],
                ['Status', 'status', 'status', 16],
                ['Planned start', 'confirmed_start_date', 'date', 13],
                ['Planned end', 'confirmed_end_date', 'date', 13],
                ['Confirmed on', 'confirmed_at', 'date', 13],
            ]],
            ReportExport::TYPE_WAIVERS => ['title' => 'Leave Waivers Report', 'columns' => [
                ['Employee', 'employee.full_name', 'text', 24],
                ['Leave type', 'leave_type.name', 'text', 18],
                ['Cycle start', 'leave_cycle_start', 'date', 13],
                ['Cycle end', 'leave_cycle_end', 'date', 13],
                ['Requested action', 'requested_action', 'status', 20],
                ['Status', 'status', 'status', 16],
                ['Requested on', 'created_at', 'date', 13],
                ['Reviewed on', 'reviewed_at', 'date', 13],
            ]],
            ReportExport::TYPE_RETURNS => ['title' => 'Return & Late-Return Cases Report', 'columns' => [
                ['Employee', 'employee.full_name', 'text', 24],
                ['Leave reference', 'leave_request.ref', 'text', 15],
                ['Leave type', 'leave_request.leave_type.name', 'text', 18],
                ['Expected return', 'expected_return_date', 'date', 14],
                ['Actual return', 'actual_return_date', 'date', 14],
                ['Status', 'status', 'status', 16],
                ['Late days', 'late_days', 'number', 10, true],
                ['Excused days', 'excused_days', 'number', 10, true],
                ['Unauthorised days', 'unauthorised_days', 'number', 12, true],
                ['Deducted days', 'deducted_days', 'number', 11, true],
            ]],
            ReportExport::TYPE_BALANCE => ['title' => 'Leave Balances Report', 'columns' => [
                ['Employee', 'employee_name', 'text', 26],
                ['Department', 'department_id', 'department', 24],
                ['Zone', 'zone_id', 'zone', 16],
                ['Leave type', 'leave_type_name', 'text', 20],
                ['Days used', 'usage_days', 'number', 11, true],
                ['Credits', 'ledger_credits', 'number', 11, true],
                ['Debits', 'ledger_debits', 'number', 11, true],
                ['Available', 'available_days', 'number', 11],
            ]],
            ReportExport::TYPE_PAYMENTS => ['title' => 'Payment Cases Report', 'columns' => [
                ['Case', 'id', 'text', 8],
                ['Employee', 'employee.full_name', 'text', 24],
                ['Department', 'employee.department.name', 'text', 22],
                ['Leave reference', 'leave_request.ref', 'text', 15],
                ['Leave type', 'leave_type.name', 'text', 18],
                ['Payment type', 'payment_type', 'status', 16],
                ['Status', 'status', 'status', 18],
                ['Eligible amount', 'eligible_amount', 'money', 15],
                ['Payable amount', 'calculated_amount', 'money', 15],
                ['Currency', 'currency', 'text', 9],
                ['Submitted', 'submitted_at', 'date', 13],
                ['Paid on', 'paid_at', 'date', 13],
            ]],
            ReportExport::TYPE_POLICIES => ['title' => 'Leave Policies Report', 'columns' => [
                ['Leave type', 'leave_type.name', 'text', 22],
                ['Version', 'version', 'text', 9],
                ['Status', 'status', 'status', 14],
                ['Max days / year', 'max_days_per_year', 'number', 13],
                ['Max days / request', 'max_days_per_request', 'number', 14],
                ['Min. tenure (months)', 'min_tenure_months', 'number', 14],
                ['Notice (days)', 'min_notice_days', 'number', 12],
                ['Needs documents', 'requires_documents', 'bool', 13],
                ['Carry-over max', 'carry_over_max', 'number', 12],
                ['Effective from', 'effective_from', 'date', 13],
                ['Effective to', 'effective_to', 'date', 13],
                ['Regulation', 'regulation_reference', 'text', 22],
            ]],
            ReportExport::TYPE_APPROVAL_PERFORMANCE => ['title' => 'Approval Performance Report', 'columns' => [
                ['Request', 'request_ref', 'text', 15],
                ['Employee', 'employee_name', 'text', 24],
                ['Leave type', 'assignment.request.leave_type.name', 'text', 18],
                ['Approval step', 'assigned_role_id', 'role', 22],
                ['Decision', 'decision', 'status', 14],
                ['Decided by', 'actor.employee.full_name', 'text', 24],
                ['Decided on', 'acted_at', 'datetime', 18],
            ]],
            ReportExport::TYPE_DOCUMENTS => ['title' => 'Official Documents Report', 'columns' => [
                ['Document', 'document_type', 'status', 18],
                ['Version', 'document_version', 'text', 9],
                ['Request', 'leave_request.ref', 'text', 15],
                ['Employee', 'leave_request.employee.full_name', 'text', 24],
                ['Leave type', 'leave_request.leave_type.name', 'text', 18],
                ['Generated on', 'generated_at', 'datetime', 18],
                ['Generated by', fn ($r) => Arr::get($r, 'generator.full_name') ?? Arr::get($r, 'generator.name'), 'text', 22],
                ['State', fn ($r) => Arr::get($r, 'revoked_at') ? 'Revoked' : 'Active', 'text', 10],
            ]],
            ReportExport::TYPE_AUDIT => ['title' => 'Audit History Report', 'columns' => [
                ['When', 'created_at', 'datetime', 18],
                ['Record type', 'entity_type', 'status', 20],
                ['Record id', 'entity_id', 'text', 16],
                ['Action', 'action', 'text', 24],
                ['By', fn ($r) => Arr::get($r, 'actor.employee.full_name') ?? Arr::get($r, 'actor.name'), 'text', 24],
                ['Reason', 'reason', 'text', 30],
            ]],
            default => ['title' => 'Report', 'columns' => [['Value', 'id', 'text', 20]]],
        };
    }
}
