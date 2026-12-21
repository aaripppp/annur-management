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
        Schema::create('employee_work_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('school_unit_id')
                ->nullable()
                ->constrained('school_units')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->unsignedTinyInteger('weekday');
            $table->boolean('is_working_day');
            $table->foreignId('work_shift_id')
                ->nullable()
                ->constrained('work_shifts')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->uuid('revision_key');
            $table->text('change_reason');
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->foreignId('ended_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();

            $table->unique(
                ['employee_id', 'weekday', 'effective_from'],
                'employee_schedules_employee_weekday_start_unique',
            );
            $table->index(
                ['employee_id', 'weekday', 'effective_from', 'effective_until'],
                'employee_schedules_employee_weekday_period_idx',
            );
            $table->index(
                ['school_unit_id', 'effective_from', 'effective_until'],
                'employee_schedules_unit_period_idx',
            );
            $table->index('revision_key', 'employee_schedules_revision_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_work_schedules');
    }
};
