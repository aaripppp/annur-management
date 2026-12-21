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
        Schema::create('employee_attendance_session_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees', 'id', 'easc_employee_fk')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->date('work_date');
            $table->string('occurrence_key', 100);
            $table->foreignId('employee_attendance_id')
                ->nullable()
                ->constrained('employee_attendances', 'id', 'easc_attendance_fk')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->string('attendance_source', 30);
            $table->foreignId('work_shift_id')
                ->nullable()
                ->constrained('work_shifts', 'id', 'easc_shift_fk')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->string('target_origin', 30);
            $table->string('administrative_status', 30);
            $table->text('reason');

            $table->string('work_shift_code', 30)->nullable();
            $table->string('work_shift_name')->nullable();
            $table->foreignId('school_unit_id')
                ->nullable()
                ->constrained('school_units', 'id', 'easc_unit_fk')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->string('school_unit_code', 30)->nullable();
            $table->string('school_unit_name')->nullable();
            $table->dateTime('scheduled_start_at')->nullable();
            $table->dateTime('scheduled_end_at')->nullable();

            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users', 'id', 'easc_editor_fk')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'occurrence_key'], 'easc_employee_occurrence_unique');
            $table->unique('employee_attendance_id', 'easc_attendance_unique');
            $table->index(['employee_id', 'work_date'], 'easc_employee_work_date_idx');
            $table->index(['work_shift_id', 'work_date'], 'easc_shift_work_date_idx');
            $table->index(['school_unit_id', 'work_date'], 'easc_unit_work_date_idx');
            $table->index(['administrative_status', 'work_date'], 'easc_status_work_date_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_attendance_session_corrections');
    }
};
