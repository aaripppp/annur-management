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
        Schema::create('payroll_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_id')
                ->constrained('payrolls')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();
            $table->foreignId('payroll_component_id')
                ->constrained('payroll_components')
                ->cascadeOnUpdate()
                ->restrictOnDelete();

            $table->string('component_code', 50);
            $table->string('component_name', 150);
            $table->string('component_type', 20);
            $table->string('calculation_method', 40);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('tu_can_input_quantity')->default(false);

            $table->decimal('quantity', 12, 2)->nullable();
            $table->decimal('rate', 15, 2)->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->timestamps();

            $table->unique(
                ['payroll_id', 'payroll_component_id'],
                'payroll_items_payroll_component_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payroll_items');
    }
};
