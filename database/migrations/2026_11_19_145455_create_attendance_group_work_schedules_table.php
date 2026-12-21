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
        Schema::create('attendance_group_work_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_group_id')->constrained('attendance_groups', 'id', 'agws_group_fk')->cascadeOnUpdate()->restrictOnDelete();
            $table->unsignedTinyInteger('weekday');
            $table->boolean('is_working_day');
            $table->foreignId('work_shift_id')->nullable()->constrained('work_shifts', 'id', 'agws_shift_fk')->cascadeOnUpdate()->restrictOnDelete();
            $table->unsignedSmallInteger('late_tolerance_minutes')->default(0);
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->uuid('revision_key');
            $table->text('change_reason');
            $table->foreignId('created_by')->constrained('users', 'id', 'agws_creator_fk')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users', 'id', 'agws_ender_fk')->cascadeOnUpdate()->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users', 'id', 'agws_canceller_fk')->cascadeOnUpdate()->nullOnDelete();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();

            $table->unique(['attendance_group_id', 'weekday', 'effective_from'], 'agws_group_day_from_uniq');
            $table->index(['attendance_group_id', 'weekday', 'effective_from', 'effective_until'], 'agws_group_day_period_idx');
            $table->index('revision_key', 'agws_revision_idx');
            $table->index(['work_shift_id', 'effective_from'], 'agws_shift_from_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_group_work_schedules');
    }
};
