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
        Schema::create('attendance_group_date_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_group_id')->constrained('attendance_groups', 'id', 'agdr_group_fk')->restrictOnUpdate()->restrictOnDelete();
            $table->date('work_date');
            $table->string('rule_type', 20);
            $table->foreignId('work_shift_id')->nullable()->constrained('work_shifts', 'id', 'agdr_shift_fk')->cascadeOnUpdate()->restrictOnDelete();
            $table->text('reason');
            $table->foreignId('created_by')->constrained('users', 'id', 'agdr_creator_fk')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users', 'id', 'agdr_voider_fk')->cascadeOnUpdate()->nullOnDelete();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->unsignedBigInteger('active_group_id')->nullable()->storedAs('CASE WHEN voided_at IS NULL THEN attendance_group_id ELSE NULL END');
            $table->date('active_work_date')->nullable()->storedAs('CASE WHEN voided_at IS NULL THEN work_date ELSE NULL END');

            $table->unique(['active_group_id', 'active_work_date'], 'agdr_active_group_date_uniq');
            $table->index(['attendance_group_id', 'work_date', 'voided_at'], 'agdr_group_date_void_idx');
            $table->index(['work_shift_id', 'work_date'], 'agdr_shift_date_idx');
            $table->index(['created_by', 'created_at'], 'agdr_creator_time_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_group_date_rules');
    }
};
