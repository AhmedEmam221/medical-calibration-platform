<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('certificate_records', function (Blueprint $table) {
            $table->id();
            $table->string('certificate_number', 40)->unique();
            $table->foreignId('calibration_report_id')->constrained('calibration_reports')->restrictOnDelete()->unique();
            $table->foreignId('calibration_request_id')->constrained('calibration_requests')->restrictOnDelete();
            $table->foreignId('equipment_id')->constrained('equipment')->restrictOnDelete();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('issued_by_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('issued_at');
            // ISSUED | REVOKED
            $table->string('status', 16)->default('ISSUED');
            $table->string('verification_code', 24)->unique();
            $table->string('file_path')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status'], 'certificates_org_status_idx');
            $table->index('equipment_id', 'certificates_equipment_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('certificate_records');
    }
};
