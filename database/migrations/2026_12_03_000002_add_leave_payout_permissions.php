<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Leave Payments page gets its own switches in the permission matrix:
 *
 *   leave_payouts.view       open the page and see the payments you have a part in
 *   leave_payouts.view_all   see every employee's payment
 *   leave_payouts.mark_paid  record that an approved paid leave has been paid
 *
 * These are only the starting grants; administrators change them in the matrix.
 */
return new class extends Migration
{
    /** @var array<string,string> action => hint */
    private array $actions = [
        'view' => 'Open Leave Payments and see your own payments and those you approved.',
        'view_all' => 'See the payment record of every employee.',
        'mark_paid' => 'Record that an approved paid leave has been paid (Finance).',
    ];

    public function up(): void
    {
        DB::table('modules')->updateOrInsert(
            ['id' => 'leave_payouts'],
            ['label' => 'Leave Payments', 'description' => 'Payment record of approved paid leave.', 'is_active' => true]
        );

        $references = config('permission_enforcement.references', []);
        $ids = [];

        foreach ($this->actions as $action => $hint) {
            $code = "leave_payouts.{$action}";
            DB::table('permissions')->updateOrInsert(['code' => $code], [
                'module' => 'leave_payouts',
                'action' => $action,
                'label' => $action,
                'hint' => $hint,
                'status' => 'implemented',
                'active' => true,
                'enforcement_reference' => $references[$code] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $ids[$action] = DB::table('permissions')->where('code', $code)->value('id');
        }

        $grants = [
            'view' => DB::table('roles')->pluck('id')->all(),
            'view_all' => ['ACCOUNTING', 'HR', 'FINAL_AUTHORITY', 'BREAK_GLASS', 'ROLE_DEPUTY_DPP'],
            'mark_paid' => ['ACCOUNTING', 'FINAL_AUTHORITY', 'BREAK_GLASS'],
        ];

        foreach ($grants as $action => $roleIds) {
            foreach (DB::table('roles')->whereIn('id', $roleIds)->pluck('id') as $roleId) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role_id' => $roleId, 'permission_id' => $ids[$action]],
                    []
                );
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->where('module', 'leave_payouts')->pluck('id');
        DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        DB::table('modules')->where('id', 'leave_payouts')->delete();
    }
};
