<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('equipment_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equipment_id')->constrained('equipment')->cascadeOnDelete();
            $table->foreignId('uploaded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            // manual | certificate | calibration_report | other
            $table->string('document_type', 32)->default('other');
            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime_type', 128);
            $table->unsignedBigInteger('file_size');
            $table->timestamps();

            $table->index('equipment_id', 'equipment_documents_equipment_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('equipment_documents');
    }
};
