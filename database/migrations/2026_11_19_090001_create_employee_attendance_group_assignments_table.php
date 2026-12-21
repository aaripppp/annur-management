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
        Schema::create('employee_attendance_group_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees', 'id', 'eaga_employee_fk')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('attendance_group_id')
                ->constrained('attendance_groups', 'id', 'eaga_group_fk')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users', 'id', 'eaga_creator_fk')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->text('reason');
            $table->timestamps();

            $table->unique(
                ['employee_id', 'effective_from'],
                'eaga_employee_from_uniq',
            );
            $table->index(
                ['employee_id', 'effective_from', 'effective_until'],
                'eaga_employee_period_idx',
            );
            $table->index(
                ['attendance_group_id', 'effective_from', 'effective_until'],
                'eaga_group_period_idx',
            );
            $table->index(['created_by', 'created_at'], 'eaga_creator_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_attendance_group_assignments');
    }
};
