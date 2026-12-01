<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** When Finance recorded an approved paid leave as paid, and who did. */
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dateTime('paid_marked_at')->nullable()->after('is_paid');
            $table->string('paid_marked_by')->nullable()->after('paid_marked_at')->index();
            $table->string('payment_note', 500)->nullable()->after('paid_marked_by');
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropIndex(['paid_marked_by']);
            $table->dropColumn(['paid_marked_at', 'paid_marked_by', 'payment_note']);
        });
    }
};
