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
        Schema::table('payrolls', function (Blueprint $table) {
            $table->date('employee_joined_at')->nullable()->after('position');
        });

        // Best-effort backfill for existing payroll snapshots.
        // This does not guarantee historical TMT when the employee master record
        // was changed after the payroll period; only newly created payrolls get
        // the TMT snapshot at generation time.
        DB::table('payrolls')
            ->whereNull('employee_joined_at')
            ->orderBy('id')
            ->chunkById(200, function ($payrolls): void {
                foreach ($payrolls as $payroll) {
                    $joinedAt = DB::table('employees')
                        ->where('id', $payroll->employee_id)
                        ->value('joined_at');

                    if (filled($joinedAt)) {
                        DB::table('payrolls')
                            ->where('id', $payroll->id)
                            ->whereNull('employee_joined_at')
                            ->update(['employee_joined_at' => $joinedAt]);
                    }
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payrolls', function (Blueprint $table) {
            $table->dropColumn('employee_joined_at');
        });
    }
};
