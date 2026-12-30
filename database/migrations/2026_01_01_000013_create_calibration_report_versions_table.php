<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('calibration_report_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calibration_report_id')->constrained('calibration_reports')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            // Once submitted, a version is an immutable snapshot kept for audit purposes.
            $table->boolean('is_submitted')->default(false);
            $table->timestamp('submitted_at')->nullable();
            $table->date('calibration_date')->nullable();
            $table->date('next_due_date')->nullable();
            // PASS | FAIL | INCONCLUSIVE
            $table->string('overall_result', 16)->nullable();
            $table->text('summary')->nullable();
            $table->json('environmental_conditions')->nullable();
            $table->json('standards_used')->nullable();
            $table->timestamps();

            $table->unique(['calibration_report_id', 'version_number'], 'crv_report_version_unique');
            $table->index(['calibration_report_id', 'is_submitted'], 'crv_report_submitted_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('calibration_report_versions');
    }
};
