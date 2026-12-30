<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('calibration_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calibration_request_id')->constrained('calibration_requests')->cascadeOnDelete();
            $table->foreignId('equipment_id')->constrained('equipment')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['calibration_request_id', 'equipment_id'], 'request_items_request_equipment_unique');
            $table->index('equipment_id', 'request_items_equipment_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('calibration_request_items');
    }
};
