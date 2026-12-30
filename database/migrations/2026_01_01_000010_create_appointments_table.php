<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calibration_request_id')->constrained('calibration_requests')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->date('scheduled_date');
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->string('location')->nullable();
            // SCHEDULED | COMPLETED | CANCELLED
            $table->string('status', 20)->default('SCHEDULED');
            $table->text('notes')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['calibration_request_id', 'status'], 'appointments_request_status_idx');
            $table->index('scheduled_date', 'appointments_scheduled_date_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('appointments');
    }
};
