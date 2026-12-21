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
        Schema::table('employee_attendance_session_corrections', function (Blueprint $table) {
            $table->text('reason')->nullable()->change();
        });

        Schema::table('employee_attendance_daily_decisions', function (Blueprint $table) {
            $table->text('reason')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employee_attendance_session_corrections', function (Blueprint $table) {
            $table->text('reason')->nullable(false)->change();
        });

        Schema::table('employee_attendance_daily_decisions', function (Blueprint $table) {
            $table->text('reason')->nullable(false)->change();
        });
    }
};
