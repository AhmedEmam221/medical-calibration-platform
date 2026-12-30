<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('report_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calibration_report_id')->constrained('calibration_reports')->cascadeOnDelete();
            $table->foreignId('calibration_report_version_id')->nullable()->constrained('calibration_report_versions')->nullOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            // TECHNICAL | FINAL
            $table->string('stage', 16);
            // PENDING | APPROVED | RETURNED
            $table->string('decision', 16)->default('PENDING');
            $table->text('comments')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['calibration_report_id', 'stage'], 'report_reviews_report_stage_idx');
            $table->index('reviewer_id', 'report_reviews_reviewer_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('report_reviews');
    }
};
