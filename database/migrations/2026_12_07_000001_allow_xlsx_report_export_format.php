<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The format column was an enum of csv|pdf; Excel files need a third value. */
    public function up(): void
    {
        Schema::table('report_exports', function (Blueprint $table) {
            $table->string('format', 10)->change();
        });
    }

    public function down(): void
    {
        // Left as a string: narrowing it back to an enum could reject stored xlsx rows.
    }
};
