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
        Schema::create('schedule_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees')
                ->restrictOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('school_unit_id')
                ->nullable()
                ->constrained('school_units')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->date('work_date');
            $table->string('exception_type', 30);
            $table->foreignId('work_shift_id')
                ->nullable()
                ->constrained('work_shifts')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->time('custom_start_time')->nullable();
            $table->time('custom_end_time')->nullable();
            $table->boolean('custom_ends_next_day')->nullable();
            $table->text('reason');
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->foreignId('replaces_exception_id')
                ->nullable()
                ->constrained('schedule_exceptions')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->unsignedBigInteger('active_employee_id')
                ->nullable()
                ->storedAs('CASE WHEN voided_at IS NULL THEN employee_id ELSE NULL END');
            $table->date('active_work_date')
                ->nullable()
                ->storedAs('CASE WHEN voided_at IS NULL THEN work_date ELSE NULL END');

            $table->unique(
                ['active_employee_id', 'active_work_date'],
                'schedule_exceptions_active_occurrence_unique',
            );
            $table->index(
                ['employee_id', 'work_date', 'voided_at'],
                'schedule_exceptions_employee_date_voided_idx',
            );
            $table->index(['school_unit_id', 'work_date'], 'schedule_exceptions_unit_date_idx');
            $table->index('work_shift_id', 'schedule_exceptions_shift_idx');
            $table->index(['created_by', 'created_at'], 'schedule_exceptions_actor_created_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_exceptions');
    }
};
