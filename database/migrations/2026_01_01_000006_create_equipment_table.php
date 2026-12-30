<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('equipment', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('category_id')->constrained('equipment_categories')->restrictOnDelete();
            $table->string('name');
            $table->string('manufacturer')->nullable();
            $table->string('model')->nullable();
            $table->string('serial_number', 120);
            $table->string('asset_tag', 120)->nullable();
            $table->unsignedSmallInteger('calibration_interval_months')->default(12);
            $table->date('last_calibration_date')->nullable();
            $table->date('next_calibration_due_date')->nullable();
            // operational | maintenance | out_of_service | retired
            $table->string('equipment_operational_status', 32)->default('operational');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'serial_number'], 'equipment_org_serial_unique');
            $table->index(['organization_id', 'branch_id'], 'equipment_org_branch_idx');
            $table->index('next_calibration_due_date', 'equipment_next_due_idx');
            $table->index('equipment_operational_status', 'equipment_operational_status_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('equipment');
    }
};
