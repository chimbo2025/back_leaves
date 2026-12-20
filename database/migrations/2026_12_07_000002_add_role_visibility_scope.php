<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who sees whose leave requests, beyond their own and the ones they approve:
 *
 *  - a role can carry a visibility scope (department, division or unit). Its
 *    holders see the requests of staff in THEIR OWN department / division /
 *    unit (and the divisions and units beneath it), with no separate head
 *    appointment needed;
 *  - the Deputy DPP sees every request (requests.view_cross_zone).
 *
 * Existing head roles are given the matching scope as a starting point;
 * administrators change it on the role form.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->string('visibility_scope', 20)->nullable()->after('approval_tier');
        });

        foreach ([
            'DEPT_HEAD' => 'department',
            'ROLE_INTERNAL_DIRECTOR' => 'department',
            'ROLE_DIVISION_HEAD_MKUU_WA_KITENGO' => 'division',
            'ROLE_HEAD_OF_UNIT' => 'unit',
        ] as $roleId => $scope) {
            DB::table('roles')->where('id', $roleId)->update(['visibility_scope' => $scope]);
        }

        $permissionId = DB::table('permissions')->where('code', 'requests.view_cross_zone')->value('id');
        if ($permissionId) {
            foreach (DB::table('roles')->whereIn('id', ['ROLE_DEPUTY_DPP', 'DEPUTY_DPP'])->pluck('id') as $roleId) {
                DB::table('role_permissions')->updateOrInsert(['role_id' => $roleId, 'permission_id' => $permissionId], []);
            }
        }
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('visibility_scope');
        });
    }
};
