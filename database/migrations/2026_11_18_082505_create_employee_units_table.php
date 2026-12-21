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
        Schema::create('employee_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('school_unit_id')
                ->constrained('school_units')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(
                ['employee_id', 'school_unit_id', 'effective_from'],
                'employee_units_employee_unit_start_unique',
            );
            $table->index(
                ['employee_id', 'effective_from', 'effective_until'],
                'employee_units_employee_period_idx',
            );
            $table->index(
                ['school_unit_id', 'effective_from', 'effective_until'],
                'employee_units_unit_period_idx',
            );
            $table->index(
                ['employee_id', 'is_primary', 'effective_from', 'effective_until'],
                'employee_units_primary_period_idx',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_units');
    }
};
