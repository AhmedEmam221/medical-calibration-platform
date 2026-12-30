<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('calibration_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_number', 32)->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('requested_by_id')->constrained('users')->restrictOnDelete();
            $table->text('description')->nullable();
            // LOW | NORMAL | HIGH | URGENT
            $table->string('priority', 16)->default('NORMAL');
            // See App\Support\CalibrationStatus for the authoritative list of values.
            $table->string('status', 40)->default('NEW');
            $table->date('scheduled_date')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('work_started_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'status'], 'requests_org_status_idx');
            $table->index(['branch_id', 'status'], 'requests_branch_status_idx');
            $table->index(['status', 'scheduled_date'], 'requests_status_schedule_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('calibration_requests');
    }
};
