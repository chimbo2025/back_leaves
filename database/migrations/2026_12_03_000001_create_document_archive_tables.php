<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Document history kept in the database, so it survives redeployments of a
     * host whose disk is not persistent.
     *
     * No foreign keys: an archived letter is a record in its own right.
     */
    public function up(): void
    {
        Schema::create('leave_letter_snapshots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('leave_request_id')->index();
            $table->string('kind', 20);
            $table->unsignedInteger('version');
            $table->string('reference')->nullable();
            $table->string('status', 40);
            $table->longText('data');
            $table->string('content_hash', 64);
            $table->string('created_by_employee_id')->nullable();
            $table->timestamps();
            $table->unique(['leave_request_id', 'kind', 'version'], 'lls_request_kind_version_unique');
        });

        Schema::create('leave_document_contents', function (Blueprint $table) {
            $table->unsignedBigInteger('leave_document_id')->primary();
            $table->longText('content');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_document_contents');
        Schema::dropIfExists('leave_letter_snapshots');
    }
};
