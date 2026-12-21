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
        Schema::create('work_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_unit_id')
                ->nullable()
                ->constrained('school_units')
                ->restrictOnUpdate()
                ->restrictOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->time('start_time');
            $table->time('end_time');
            $table->boolean('ends_next_day')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamps();

            $table->unsignedBigInteger('scope_school_unit_id')
                ->storedAs('COALESCE(school_unit_id, 0)');

            $table->unique(
                ['scope_school_unit_id', 'code'],
                'work_shifts_scope_code_unique',
            );
            $table->index('code', 'work_shifts_code_idx');
            $table->index(['school_unit_id', 'is_active'], 'work_shifts_unit_active_idx');
            $table->index(['is_active', 'name'], 'work_shifts_active_name_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('work_shifts');
    }
};
