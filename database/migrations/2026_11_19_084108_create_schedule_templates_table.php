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
        Schema::create('schedule_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('school_unit_id')
                ->nullable()
                ->constrained('school_units')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->string('employment_type', 30)->nullable();
            $table->string('position_hint')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'name'], 'schedule_templates_active_name_idx');
            $table->index(['school_unit_id', 'is_active'], 'schedule_templates_unit_active_idx');
            $table->index(['employment_type', 'is_active'], 'schedule_templates_employment_active_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_templates');
    }
};
