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
        Schema::create('thr_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thr_transaction_id')->constrained('thr_transactions')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('payroll_component_id')->nullable()->constrained('payroll_components')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('component_key', 50);
            $table->string('component_code', 50)->nullable();
            $table->string('component_name', 150);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->decimal('amount', 15, 2)->default(0);
            $table->timestamps();

            $table->unique(['thr_transaction_id', 'component_key'], 'thr_items_transaction_component_unique');
            $table->index('component_key', 'thr_items_component_key_idx');
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement(<<<'SQL'
                CREATE TRIGGER thr_items_validate_amount_insert
                BEFORE INSERT ON thr_items
                WHEN NEW.amount < 0
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid THR item amount');
                END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER thr_items_validate_amount_update
                BEFORE UPDATE ON thr_items
                WHEN NEW.amount < 0
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid THR item amount');
                END
            SQL);

            return;
        }

        DB::statement(<<<'SQL'
            ALTER TABLE thr_items
            ADD CONSTRAINT thr_items_amount_nonnegative_check
            CHECK (amount >= 0)
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS thr_items_validate_amount_insert');
            DB::statement('DROP TRIGGER IF EXISTS thr_items_validate_amount_update');
        }

        Schema::dropIfExists('thr_items');
    }
};
