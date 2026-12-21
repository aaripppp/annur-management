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
        Schema::create('employee_attendance_daily_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees', 'id', 'eadd_employee_fk')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->date('work_date');
            $table->string('administrative_status', 30);
            $table->text('reason');
            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users', 'id', 'eadd_editor_fk')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'work_date'], 'eadd_employee_work_date_unique');
            $table->index(['administrative_status', 'work_date'], 'eadd_status_work_date_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_attendance_daily_decisions');
    }
};
