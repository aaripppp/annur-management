<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('attendance_location_school_unit', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_location_id')
                ->constrained('attendance_locations')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();
            $table->foreignId('school_unit_id')
                ->constrained('school_units')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();

            $table->unique(
                ['attendance_location_id', 'school_unit_id'],
                'attendance_location_school_unit_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_location_school_unit');
    }
};
