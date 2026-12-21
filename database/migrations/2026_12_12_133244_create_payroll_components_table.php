<?php

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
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
        Schema::create('payroll_components', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 150);
            $table->enum('type', array_column(PayrollComponentType::cases(), 'value'));
            $table->enum('calculation_method', array_column(PayrollCalculationMethod::cases(), 'value'));
            $table->boolean('tu_can_input_quantity')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(
                ['is_active', 'type', 'sort_order'],
                'payroll_components_active_type_sort_idx',
            );
        });

        $this->addTuQuantityInputConstraint();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payroll_components');
    }

    private function addTuQuantityInputConstraint(): void
    {
        $quantityMethods = "'attendance_quantity_x_rate', 'manual_quantity_x_rate'";

        if (DB::getDriverName() === 'sqlite') {
            DB::statement(<<<SQL
                CREATE TRIGGER payroll_components_validate_tu_quantity_insert
                BEFORE INSERT ON payroll_components
                WHEN NEW.tu_can_input_quantity = 1
                    AND NEW.calculation_method NOT IN ({$quantityMethods})
                BEGIN
                    SELECT RAISE(ABORT, 'TU quantity input requires a quantity-based calculation method');
                END
            SQL);
            DB::statement(<<<SQL
                CREATE TRIGGER payroll_components_validate_tu_quantity_update
                BEFORE UPDATE ON payroll_components
                WHEN NEW.tu_can_input_quantity = 1
                    AND NEW.calculation_method NOT IN ({$quantityMethods})
                BEGIN
                    SELECT RAISE(ABORT, 'TU quantity input requires a quantity-based calculation method');
                END
            SQL);

            return;
        }

        DB::statement(<<<SQL
            ALTER TABLE payroll_components
            ADD CONSTRAINT payroll_components_tu_quantity_method_check
            CHECK (
                tu_can_input_quantity = 0
                OR calculation_method IN ({$quantityMethods})
            )
        SQL);
    }
};
