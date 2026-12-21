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
        Schema::table('employee_attendances', function (Blueprint $table) {
            $table->index(
                ['check_in_selfie_deleted_at', 'check_in_selfie_captured_at', 'id'],
                'employee_attendances_check_in_selfie_retention_idx',
            );
            $table->index(
                ['check_out_selfie_deleted_at', 'check_out_selfie_captured_at', 'id'],
                'employee_attendances_check_out_selfie_retention_idx',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employee_attendances', function (Blueprint $table) {
            $table->dropIndex('employee_attendances_check_in_selfie_retention_idx');
            $table->dropIndex('employee_attendances_check_out_selfie_retention_idx');
        });
    }
};
