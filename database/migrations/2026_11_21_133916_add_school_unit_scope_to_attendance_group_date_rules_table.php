<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'attendance_group_date_rules';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'school_unit_id')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->foreignId('school_unit_id')
                    ->nullable()
                    ->constrained('school_units', 'id', 'agdr_unit_fk')
                    ->restrictOnUpdate()
                    ->restrictOnDelete();

                $table->unsignedBigInteger('unit_scope_school_unit_id')
                    ->storedAs('COALESCE(school_unit_id, 0)');

                $table->unsignedBigInteger('active_unit_scope_school_unit_id')
                    ->nullable()
                    ->storedAs('CASE WHEN voided_at IS NULL THEN COALESCE(school_unit_id, 0) ELSE NULL END');
            });
        }

        $indexes = $this->indexNames();

        Schema::table(self::TABLE, function (Blueprint $table) use ($indexes): void {
            if (! in_array('agdr_active_scope_date_uniq', $indexes, true)) {
                $table->unique(
                    ['active_group_id', 'active_unit_scope_school_unit_id', 'active_work_date'],
                    'agdr_active_scope_date_uniq',
                );
            }

            if (! in_array('agdr_scope_date_void_idx', $indexes, true)) {
                $table->index(
                    ['attendance_group_id', 'unit_scope_school_unit_id', 'work_date', 'voided_at'],
                    'agdr_scope_date_void_idx',
                );
            }
        });

        $indexes = $this->indexNames();

        Schema::table(self::TABLE, function (Blueprint $table) use ($indexes): void {
            if (in_array('agdr_active_group_date_uniq', $indexes, true)) {
                $table->dropUnique('agdr_active_group_date_uniq');
            }

            if (in_array('agdr_group_date_void_idx', $indexes, true)) {
                $table->dropIndex('agdr_group_date_void_idx');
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
            if (in_array('agdr_active_scope_date_uniq', $indexes, true)) {
                $table->dropUnique('agdr_active_scope_date_uniq');
            }

            if (in_array('agdr_scope_date_void_idx', $indexes, true)) {
                $table->dropIndex('agdr_scope_date_void_idx');
            }
        });

        if (Schema::hasColumn(self::TABLE, 'active_unit_scope_school_unit_id')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropColumn('active_unit_scope_school_unit_id');
            });
        }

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
            if (! in_array('agdr_active_group_date_uniq', $indexes, true)) {
                $table->unique(['active_group_id', 'active_work_date'], 'agdr_active_group_date_uniq');
            }

            if (! in_array('agdr_group_date_void_idx', $indexes, true)) {
                $table->index(['attendance_group_id', 'work_date', 'voided_at'], 'agdr_group_date_void_idx');
            }
        });
    }

    /** @return list<string> */
    private function indexNames(): array
    {
        return array_column(Schema::getIndexes(self::TABLE), 'name');
    }
};
