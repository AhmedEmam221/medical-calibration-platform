<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('calibration_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calibration_request_id')->constrained('calibration_requests')->cascadeOnDelete();
            $table->foreignId('equipment_id')->constrained('equipment')->restrictOnDelete();
            $table->foreignId('engineer_id')->constrained('users')->restrictOnDelete();
            // DRAFT | SUBMITTED | UNDER_TECHNICAL_REVIEW | RETURNED_FOR_CORRECTION |
            // TECHNICALLY_APPROVED | FINAL_APPROVED | CERTIFICATE_ISSUED
            $table->string('status', 40)->default('DRAFT');
            // Pointer to the latest calibration_report_versions row (no DB FK: circular reference).
            $table->unsignedBigInteger('current_version_id')->nullable()->index();
            // Denormalised from the current version for filtering/listing.
            $table->string('overall_result', 16)->nullable();
            $table->date('calibration_date')->nullable();
            $table->date('next_due_date')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('last_submitted_at')->nullable();
            $table->unsignedInteger('submission_count')->default(0);
            $table->string('last_submission_key', 100)->nullable();
            $table->timestamp('technically_approved_at')->nullable();
            $table->foreignId('technically_approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('final_approved_at')->nullable();
            $table->foreignId('final_approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['calibration_request_id', 'equipment_id'], 'reports_request_equipment_unique');
            $table->index(['engineer_id', 'status'], 'reports_engineer_status_idx');
            $table->index('status', 'reports_status_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('calibration_reports');
    }
};
