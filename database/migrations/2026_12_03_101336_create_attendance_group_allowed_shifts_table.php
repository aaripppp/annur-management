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
        Schema::create('attendance_group_allowed_shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('attendance_group_id')
                ->constrained('attendance_groups')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('work_shift_id')
                ->constrained('work_shifts')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(
                ['attendance_group_id', 'work_shift_id'],
                'attendance_group_allowed_shifts_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_group_allowed_shifts');
    }
};
