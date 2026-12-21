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
        Schema::create('schedule_template_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_template_id')
                ->constrained('schedule_templates')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday');
            $table->boolean('is_working_day');
            $table->foreignId('school_unit_id')
                ->nullable()
                ->constrained('school_units')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('work_shift_id')
                ->nullable()
                ->constrained('work_shifts')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(
                ['schedule_template_id', 'weekday'],
                'schedule_template_days_template_weekday_unique',
            );
            $table->index(['school_unit_id', 'weekday'], 'schedule_template_days_unit_weekday_idx');
            $table->index('work_shift_id', 'schedule_template_days_shift_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_template_days');
    }
};
