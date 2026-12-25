<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('thr_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnUpdate()->restrictOnDelete();
            $table->unsignedSmallInteger('period_year');
            $table->string('employee_number', 50);
            $table->string('employee_name');
            $table->string('position')->nullable();
            $table->foreignId('primary_unit_id')->constrained('school_units')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('primary_unit_code', 30);
            $table->string('primary_unit_name');
            $table->string('status', 20)->default('draft');
            $table->string('payment_status', 20)->default('unpaid');
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->string('bank_name', 100)->nullable();
            $table->text('bank_account_number')->nullable();
            $table->text('bank_account_holder_name')->nullable();
            $table->timestamp('bank_snapshot_at')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->cascadeOnUpdate()->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->cascadeOnUpdate()->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->cascadeOnUpdate()->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'period_year'], 'thr_transactions_employee_period_unique');
            $table->index(['period_year', 'status', 'payment_status'], 'thr_transactions_period_status_idx');
            $table->index(['period_year', 'primary_unit_id', 'status'], 'thr_transactions_period_unit_status_idx');
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement(<<<'SQL'
                CREATE TRIGGER thr_transactions_validate_amount_insert
                BEFORE INSERT ON thr_transactions
                WHEN NEW.total_amount < 0
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid THR total amount');
                END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER thr_transactions_validate_amount_update
                BEFORE UPDATE ON thr_transactions
                WHEN NEW.total_amount < 0
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid THR total amount');
                END
            SQL);

            return;
        }

        DB::statement(<<<'SQL'
            ALTER TABLE thr_transactions
            ADD CONSTRAINT thr_transactions_total_amount_nonnegative_check
            CHECK (total_amount >= 0)
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS thr_transactions_validate_amount_insert');
            DB::statement('DROP TRIGGER IF EXISTS thr_transactions_validate_amount_update');
        }

        Schema::dropIfExists('thr_transactions');
    }
};
