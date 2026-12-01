<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A request may name one of the statutory reasons configured for its leave
     * type (leave_reasons), and the country the employee will spend the leave
     * in when it is outside Tanzania. The reason name is snapshotted so the
     * request keeps reading correctly after a reason is edited or deleted.
     */
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('leave_reason_id')->nullable()->after('leave_type_id');
            $table->string('leave_reason_name')->nullable()->after('leave_reason_id');
            $table->string('destination_country', 120)->nullable()->after('leave_reason_name');
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropColumn(['leave_reason_id', 'leave_reason_name', 'destination_country']);
        });
    }
};
