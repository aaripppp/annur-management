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
        Schema::table('employee_work_schedules', function (Blueprint $table) {
            $table->unsignedSmallInteger('late_tolerance_minutes')
                ->nullable()
                ->after('work_shift_id');
        });

        Schema::table('attendance_group_date_rules', function (Blueprint $table) {
            $table->unsignedSmallInteger('late_tolerance_minutes')
                ->nullable()
                ->after('work_shift_id');
        });

        Schema::table('schedule_exceptions', function (Blueprint $table) {
            $table->unsignedSmallInteger('late_tolerance_minutes')
                ->nullable()
                ->after('work_shift_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('schedule_exceptions', function (Blueprint $table) {
            $table->dropColumn('late_tolerance_minutes');
        });

        Schema::table('attendance_group_date_rules', function (Blueprint $table) {
            $table->dropColumn('late_tolerance_minutes');
        });

        Schema::table('employee_work_schedules', function (Blueprint $table) {
            $table->dropColumn('late_tolerance_minutes');
        });
    }
};
