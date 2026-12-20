<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The host's disk is not shared or durable, so the drawn signature image is
// kept in the database next to its seal instead of only in a local file.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_signatures', function (Blueprint $table) {
            $table->longText('signature_image_data')->nullable()->after('signature_image_path');
        });
    }

    public function down(): void
    {
        Schema::table('approval_signatures', function (Blueprint $table) {
            $table->dropColumn('signature_image_data');
        });
    }
};
