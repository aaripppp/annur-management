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
        Schema::create('employee_payroll_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('payroll_component_id')
                ->constrained('payroll_components')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->decimal('rate', 15, 2)->nullable();
            $table->decimal('fixed_amount', 15, 2)->nullable();
            $table->decimal('default_quantity', 12, 2)->nullable();
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->timestamps();

            $table->unique(
                ['employee_id', 'payroll_component_id', 'effective_from'],
                'employee_payroll_components_employee_component_start_unique',
            );
            $table->index(
                ['employee_id', 'effective_from', 'effective_until'],
                'employee_payroll_components_employee_period_idx',
            );
            $table->index(
                ['payroll_component_id', 'effective_from', 'effective_until'],
                'employee_payroll_components_component_period_idx',
            );
        });

        $this->addIntegrityConstraints();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_payroll_components');
    }

    private function addIntegrityConstraints(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement(<<<'SQL'
                CREATE TRIGGER employee_payroll_components_validate_insert
                BEFORE INSERT ON employee_payroll_components
                WHEN NEW.rate < 0
                    OR NEW.fixed_amount < 0
                    OR NEW.default_quantity < 0
                    OR (NEW.effective_until IS NOT NULL AND NEW.effective_until <= NEW.effective_from)
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid employee payroll component values');
                END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER employee_payroll_components_validate_update
                BEFORE UPDATE ON employee_payroll_components
                WHEN NEW.rate < 0
                    OR NEW.fixed_amount < 0
                    OR NEW.default_quantity < 0
                    OR (NEW.effective_until IS NOT NULL AND NEW.effective_until <= NEW.effective_from)
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid employee payroll component values');
                END
            SQL);

            return;
        }

        DB::statement(<<<'SQL'
            ALTER TABLE employee_payroll_components
            ADD CONSTRAINT employee_payroll_components_nonnegative_values_check
            CHECK (
                (rate IS NULL OR rate >= 0)
                AND (fixed_amount IS NULL OR fixed_amount >= 0)
                AND (default_quantity IS NULL OR default_quantity >= 0)
            )
        SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE employee_payroll_components
            ADD CONSTRAINT employee_payroll_components_effective_period_check
            CHECK (effective_until IS NULL OR effective_until > effective_from)
        SQL);
    }
};
