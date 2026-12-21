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
        Schema::create('employee_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->date('work_date');
            $table->string('occurrence_key', 100);
            $table->string('attendance_source', 30);
            $table->foreignId('work_shift_id')
                ->nullable()
                ->constrained('work_shifts')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->foreignId('school_unit_id')
                ->nullable()
                ->constrained('school_units')
                ->cascadeOnUpdate()
                ->nullOnDelete();

            $table->dateTime('scheduled_start_at');
            $table->dateTime('scheduled_end_at');
            $table->unsignedSmallInteger('late_tolerance_minutes');

            $table->dateTime('check_in_at')->nullable();
            $table->foreignId('check_in_location_id')
                ->nullable()
                ->constrained('attendance_locations')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->decimal('check_in_latitude', 10, 7)->nullable();
            $table->decimal('check_in_longitude', 11, 7)->nullable();
            $table->decimal('check_in_accuracy_meters', 8, 2)->nullable();
            $table->decimal('check_in_distance_meters', 10, 3)->nullable();

            $table->dateTime('check_out_at')->nullable();
            $table->foreignId('check_out_location_id')
                ->nullable()
                ->constrained('attendance_locations')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->decimal('check_out_latitude', 10, 7)->nullable();
            $table->decimal('check_out_longitude', 11, 7)->nullable();
            $table->decimal('check_out_accuracy_meters', 8, 2)->nullable();
            $table->decimal('check_out_distance_meters', 10, 3)->nullable();

            $table->string('check_in_selfie_disk', 50)->nullable();
            $table->string('check_in_selfie_path')->nullable();
            $table->string('check_in_selfie_mime_type', 100)->nullable();
            $table->unsignedBigInteger('check_in_selfie_size_bytes')->nullable();
            $table->dateTime('check_in_selfie_captured_at')->nullable();
            $table->dateTime('check_in_selfie_deleted_at')->nullable();

            $table->string('check_out_selfie_disk', 50)->nullable();
            $table->string('check_out_selfie_path')->nullable();
            $table->string('check_out_selfie_mime_type', 100)->nullable();
            $table->unsignedBigInteger('check_out_selfie_size_bytes')->nullable();
            $table->dateTime('check_out_selfie_captured_at')->nullable();
            $table->dateTime('check_out_selfie_deleted_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['employee_id', 'occurrence_key'],
                'employee_attendances_employee_occurrence_unique',
            );
            $table->index(
                ['employee_id', 'work_date'],
                'employee_attendances_employee_work_date_idx',
            );
            $table->index(
                ['school_unit_id', 'work_date'],
                'employee_attendances_unit_work_date_idx',
            );
            $table->index(
                ['work_shift_id', 'work_date'],
                'employee_attendances_shift_work_date_idx',
            );
            $table->index('check_in_at', 'employee_attendances_check_in_idx');
            $table->index('check_out_at', 'employee_attendances_check_out_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_attendances');
    }
};
