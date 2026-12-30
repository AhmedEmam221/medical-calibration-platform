<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('calibration_measurements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('calibration_report_version_id');
            $table->string('parameter_name');
            $table->string('unit', 32)->nullable();
            $table->decimal('reference_value', 20, 6)->nullable();
            $table->decimal('measured_value', 20, 6)->nullable();
            $table->decimal('tolerance_min', 20, 6)->nullable();
            $table->decimal('tolerance_max', 20, 6)->nullable();
            $table->decimal('deviation', 20, 6)->nullable();
            $table->boolean('passed')->nullable();
            $table->text('remarks')->nullable();
            $table->unsignedInteger('sequence')->default(0);
            $table->timestamps();

            $table->foreign('calibration_report_version_id', 'cm_version_fk')
                ->references('id')->on('calibration_report_versions')->cascadeOnDelete();
            $table->index('calibration_report_version_id', 'cm_version_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('calibration_measurements');
    }
};
