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
        Schema::table('attendance_group_allowed_shifts', function (Blueprint $table): void {
            $table->unsignedInteger('sort_order')->default(0)->after('work_shift_id');
            $table->index(
                ['attendance_group_id', 'sort_order', 'work_shift_id'],
                'attendance_group_allowed_shifts_order_idx',
            );
        });

        $rows = DB::table('attendance_group_allowed_shifts')
            ->join('work_shifts', 'work_shifts.id', '=', 'attendance_group_allowed_shifts.work_shift_id')
            ->orderBy('attendance_group_allowed_shifts.attendance_group_id')
            ->orderBy('work_shifts.start_time')
            ->orderBy('work_shifts.ends_next_day')
            ->orderBy('work_shifts.end_time')
            ->orderBy('attendance_group_allowed_shifts.work_shift_id')
            ->get([
                'attendance_group_allowed_shifts.id as pivot_id',
                'attendance_group_allowed_shifts.attendance_group_id',
            ]);

        $currentGroupId = null;
        $sortOrder = 0;

        foreach ($rows as $row) {
            if ($currentGroupId !== (int) $row->attendance_group_id) {
                $currentGroupId = (int) $row->attendance_group_id;
                $sortOrder = 0;
            }

            DB::table('attendance_group_allowed_shifts')
                ->where('id', $row->pivot_id)
                ->update(['sort_order' => ++$sortOrder]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attendance_group_allowed_shifts', function (Blueprint $table): void {
            $table->dropIndex('attendance_group_allowed_shifts_order_idx');
            $table->dropColumn('sort_order');
        });
    }
};
