<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delegations become a request/approval workflow with an explicit organisation
 * scope.
 *
 *  - status: approved | pending | rejected (revocation still uses `active`)
 *  - scope_*: the exact department / zone / division / unit the delegated
 *    authority covers. NULL means "the delegator's own placement".
 *  - requested_by / reviewed_by / reviewed_at / review_note: who asked for the
 *    delegation and which authority approved or rejected it.
 *
 * Existing rows default to `approved`, so behaviour is unchanged until the
 * new flow is used.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delegations', function (Blueprint $table) {
            if (! Schema::hasColumn('delegations', 'status')) {
                $table->string('status')->default('approved')->after('active');
            }
            if (! Schema::hasColumn('delegations', 'scope_department_id')) {
                $table->string('scope_department_id')->nullable()->after('role_id');
            }
            if (! Schema::hasColumn('delegations', 'scope_division_id')) {
                $table->string('scope_division_id')->nullable()->after('scope_department_id');
            }
            if (! Schema::hasColumn('delegations', 'scope_unit_id')) {
                $table->string('scope_unit_id')->nullable()->after('scope_division_id');
            }
            if (! Schema::hasColumn('delegations', 'scope_zone_id')) {
                $table->string('scope_zone_id')->nullable()->after('scope_unit_id');
            }
            if (! Schema::hasColumn('delegations', 'requested_by')) {
                $table->string('requested_by')->nullable()->after('authorized_by');
            }
            if (! Schema::hasColumn('delegations', 'reviewed_by')) {
                $table->string('reviewed_by')->nullable()->after('requested_by');
            }
            if (! Schema::hasColumn('delegations', 'reviewed_at')) {
                $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            }
            if (! Schema::hasColumn('delegations', 'review_note')) {
                $table->text('review_note')->nullable()->after('reviewed_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('delegations', function (Blueprint $table) {
            foreach ([
                'status',
                'scope_department_id',
                'scope_division_id',
                'scope_unit_id',
                'scope_zone_id',
                'requested_by',
                'reviewed_by',
                'reviewed_at',
                'review_note',
            ] as $column) {
                if (Schema::hasColumn('delegations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
