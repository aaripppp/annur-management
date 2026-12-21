<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'attendance_group_work_schedules';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'school_unit_id')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->foreignId('school_unit_id')
                    ->nullable()
                    ->constrained('school_units', 'id', 'agws_unit_fk')
                    ->restrictOnUpdate()
                    ->restrictOnDelete();

                $table->unsignedBigInteger('unit_scope_school_unit_id')
                    ->storedAs('COALESCE(school_unit_id, 0)');
            });
        }

        $indexes = $this->indexNames();

        Schema::table(self::TABLE, function (Blueprint $table) use ($indexes): void {
            if (! in_array('agws_scope_day_from_uniq', $indexes, true)) {
                $table->unique(
                    ['attendance_group_id', 'unit_scope_school_unit_id', 'weekday', 'effective_from'],
                    'agws_scope_day_from_uniq',
                );
            }

            if (! in_array('agws_scope_day_period_idx', $indexes, true)) {
                $table->index(
                    ['attendance_group_id', 'unit_scope_school_unit_id', 'weekday', 'effective_from', 'effective_until'],
                    'agws_scope_day_period_idx',
                );
            }
        });

        $indexes = $this->indexNames();

        Schema::table(self::TABLE, function (Blueprint $table) use ($indexes): void {
            if (in_array('agws_group_day_from_uniq', $indexes, true)) {
                $table->dropUnique('agws_group_day_from_uniq');
            }

            if (in_array('agws_group_day_period_idx', $indexes, true)) {
                $table->dropIndex('agws_group_day_period_idx');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $indexes = $this->indexNames();

        Schema::table(self::TABLE, function (Blueprint $table) use ($indexes): void {
            if (in_array('agws_scope_day_from_uniq', $indexes, true)) {
                $table->dropUnique('agws_scope_day_from_uniq');
            }

            if (in_array('agws_scope_day_period_idx', $indexes, true)) {
                $table->dropIndex('agws_scope_day_period_idx');
            }
        });

        if (Schema::hasColumn(self::TABLE, 'unit_scope_school_unit_id')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropColumn('unit_scope_school_unit_id');
            });
        }

        if (Schema::hasColumn(self::TABLE, 'school_unit_id')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropForeign(['school_unit_id']);
                $table->dropColumn('school_unit_id');
            });
        }

        $indexes = $this->indexNames();

        Schema::table(self::TABLE, function (Blueprint $table) use ($indexes): void {
            if (! in_array('agws_group_day_from_uniq', $indexes, true)) {
                $table->unique(['attendance_group_id', 'weekday', 'effective_from'], 'agws_group_day_from_uniq');
            }

            if (! in_array('agws_group_day_period_idx', $indexes, true)) {
                $table->index(
                    ['attendance_group_id', 'weekday', 'effective_from', 'effective_until'],
                    'agws_group_day_period_idx',
                );
            }
        });
    }

    /** @return list<string> */
    private function indexNames(): array
    {
        return array_column(Schema::getIndexes(self::TABLE), 'name');
    }
};
