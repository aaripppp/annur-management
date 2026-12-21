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
        Schema::create('payrolls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');
            $table->date('period_start_date');
            $table->date('period_end_date');

            $table->string('employee_number', 50);
            $table->string('employee_name');
            $table->string('position')->nullable();
            $table->foreignId('primary_unit_id')
                ->constrained('school_units')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->string('primary_unit_code', 30);
            $table->string('primary_unit_name');

            $table->string('status', 20)->default('draft');
            $table->string('payment_status', 20)->default('unpaid');
            $table->decimal('total_earnings', 15, 2)->default(0);
            $table->decimal('total_deductions', 15, 2)->default(0);
            $table->decimal('net_amount', 15, 2)->default(0);

            $table->string('bank_name', 100)->nullable();
            $table->text('bank_account_number')->nullable();
            $table->text('bank_account_holder_name')->nullable();
            $table->timestamp('bank_snapshot_at')->nullable();

            $table->timestamp('finalized_at')->nullable();
            $table->foreignId('finalized_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('paid_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['employee_id', 'period_year', 'period_month'],
                'payrolls_employee_period_unique',
            );
            $table->index(
                ['period_year', 'period_month', 'status', 'payment_status'],
                'payrolls_period_status_idx',
            );
            $table->index(
                ['period_year', 'period_month', 'primary_unit_id', 'status'],
                'payrolls_period_unit_status_idx',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payrolls');
    }
};
