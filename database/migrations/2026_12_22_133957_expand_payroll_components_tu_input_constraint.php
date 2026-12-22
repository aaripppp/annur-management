<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'payroll_components';

    private const CHECK_NAME = 'payroll_components_tu_quantity_method_check';

    private const INSERT_TRIGGER = 'payroll_components_validate_tu_quantity_insert';

    private const UPDATE_TRIGGER = 'payroll_components_validate_tu_quantity_update';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            throw new RuntimeException('Tabel payroll_components tidak ditemukan.');
        }

        $this->replaceConstraint([
            'attendance_quantity_x_rate',
            'manual_quantity_x_rate',
            'manual_monthly_amount',
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (DB::table(self::TABLE)
            ->where('tu_can_input_quantity', true)
            ->where('calculation_method', 'manual_monthly_amount')
            ->exists()) {
            throw new RuntimeException(
                'Rollback dibatalkan karena terdapat komponen Nominal Manual yang diizinkan untuk input TU. Nonaktifkan izin tersebut terlebih dahulu.',
            );
        }

        $this->replaceConstraint([
            'attendance_quantity_x_rate',
            'manual_quantity_x_rate',
        ]);
    }

    /** @param list<string> $allowedMethods */
    private function replaceConstraint(array $allowedMethods): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->dropSqliteTriggers();
            $this->createSqliteTriggers($allowedMethods);

            return;
        }

        if (! $this->isMySqlFamily()) {
            throw new RuntimeException('Driver database tidak didukung untuk pembaruan constraint input TU payroll.');
        }

        $this->dropCheckConstraint();
        $this->addCheckConstraint($allowedMethods);
    }

    private function dropSqliteTriggers(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS '.self::INSERT_TRIGGER);
        DB::statement('DROP TRIGGER IF EXISTS '.self::UPDATE_TRIGGER);
    }

    /** @param list<string> $allowedMethods */
    private function createSqliteTriggers(array $allowedMethods): void
    {
        $methods = $this->quotedMethods($allowedMethods);

        DB::statement(<<<SQL
            CREATE TRIGGER payroll_components_validate_tu_quantity_insert
            BEFORE INSERT ON payroll_components
            WHEN NEW.tu_can_input_quantity = 1
                AND NEW.calculation_method NOT IN ({$methods})
            BEGIN
                SELECT RAISE(ABORT, 'TU payroll input requires an allowed calculation method');
            END
        SQL);
        DB::statement(<<<SQL
            CREATE TRIGGER payroll_components_validate_tu_quantity_update
            BEFORE UPDATE ON payroll_components
            WHEN NEW.tu_can_input_quantity = 1
                AND NEW.calculation_method NOT IN ({$methods})
            BEGIN
                SELECT RAISE(ABORT, 'TU payroll input requires an allowed calculation method');
            END
        SQL);
    }

    private function dropCheckConstraint(): void
    {
        if (! $this->hasCheckConstraint()) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement('ALTER TABLE '.self::TABLE.' DROP CONSTRAINT '.self::CHECK_NAME);

            return;
        }

        DB::statement('ALTER TABLE '.self::TABLE.' DROP CHECK '.self::CHECK_NAME);
    }

    /** @param list<string> $allowedMethods */
    private function addCheckConstraint(array $allowedMethods): void
    {
        $methods = $this->quotedMethods($allowedMethods);

        DB::statement(<<<SQL
            ALTER TABLE payroll_components
            ADD CONSTRAINT payroll_components_tu_quantity_method_check
            CHECK (
                tu_can_input_quantity = 0
                OR calculation_method IN ({$methods})
            )
        SQL);
    }

    private function isMySqlFamily(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function isMariaDb(): bool
    {
        $connection = DB::connection();

        return method_exists($connection, 'isMaria') && $connection->isMaria();
    }

    private function hasCheckConstraint(): bool
    {
        return DB::selectOne(
            <<<'SQL'
                SELECT 1
                FROM information_schema.TABLE_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA = ?
                    AND TABLE_NAME = ?
                    AND CONSTRAINT_NAME = ?
                    AND CONSTRAINT_TYPE = 'CHECK'
                LIMIT 1
            SQL,
            [DB::connection()->getDatabaseName(), self::TABLE, self::CHECK_NAME],
        ) !== null;
    }

    /** @param list<string> $methods */
    private function quotedMethods(array $methods): string
    {
        return collect($methods)
            ->map(fn (string $method): string => DB::connection()->getPdo()->quote($method))
            ->implode(', ');
    }
};
