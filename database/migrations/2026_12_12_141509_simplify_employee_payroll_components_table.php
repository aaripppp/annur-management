<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'employee_payroll_components';

    private const EFFECTIVE_PERIOD_CHECK = 'employee_payroll_components_effective_period_check';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->ensureTableIsSafeToSimplify();

        if (! Schema::hasIndex(self::TABLE, 'epc_employee_component_unique')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->unique(
                    ['employee_id', 'payroll_component_id'],
                    'epc_employee_component_unique',
                );
            });
        }

        if (! Schema::hasIndex(self::TABLE, 'epc_component_idx')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->index('payroll_component_id', 'epc_component_idx');
            });
        }

        $this->dropEffectivePeriodValidation();

        $dropEmployeeComponentStartUnique = Schema::hasIndex(
            self::TABLE,
            'employee_payroll_components_employee_component_start_unique',
        );
        $dropEmployeePeriodIndex = Schema::hasIndex(
            self::TABLE,
            'employee_payroll_components_employee_period_idx',
        );
        $dropComponentPeriodIndex = Schema::hasIndex(
            self::TABLE,
            'employee_payroll_components_component_period_idx',
        );
        $dropColumns = array_values(array_filter(
            ['effective_from', 'effective_until'],
            fn (string $column): bool => Schema::hasColumn(self::TABLE, $column),
        ));

        if ($dropEmployeeComponentStartUnique || $dropEmployeePeriodIndex || $dropComponentPeriodIndex || $dropColumns !== []) {
            Schema::table(self::TABLE, function (Blueprint $table) use (
                $dropEmployeeComponentStartUnique,
                $dropEmployeePeriodIndex,
                $dropComponentPeriodIndex,
                $dropColumns,
            ): void {
                if ($dropEmployeeComponentStartUnique) {
                    $table->dropUnique('employee_payroll_components_employee_component_start_unique');
                }

                if ($dropEmployeePeriodIndex) {
                    $table->dropIndex('employee_payroll_components_employee_period_idx');
                }

                if ($dropComponentPeriodIndex) {
                    $table->dropIndex('employee_payroll_components_component_period_idx');
                }

                if ($dropColumns !== []) {
                    $table->dropColumn($dropColumns);
                }
            });
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->createSqliteNonnegativeTriggers();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table(self::TABLE)->exists()) {
            throw new RuntimeException(
                'Rollback simplifikasi employee_payroll_components hanya aman ketika tabel kosong.',
            );
        }

        $this->dropEffectivePeriodValidation();

        $addEffectiveFrom = ! Schema::hasColumn(self::TABLE, 'effective_from');
        $addEffectiveUntil = ! Schema::hasColumn(self::TABLE, 'effective_until');

        if ($addEffectiveFrom || $addEffectiveUntil) {
            Schema::table(self::TABLE, function (Blueprint $table) use (
                $addEffectiveFrom,
                $addEffectiveUntil,
            ): void {
                if ($addEffectiveFrom) {
                    $table->date('effective_from');
                }

                if ($addEffectiveUntil) {
                    $table->date('effective_until')->nullable();
                }
            });
        }

        $addEmployeeComponentStartUnique = ! Schema::hasIndex(
            self::TABLE,
            'employee_payroll_components_employee_component_start_unique',
        );
        $addEmployeePeriodIndex = ! Schema::hasIndex(
            self::TABLE,
            'employee_payroll_components_employee_period_idx',
        );
        $addComponentPeriodIndex = ! Schema::hasIndex(
            self::TABLE,
            'employee_payroll_components_component_period_idx',
        );

        if ($addEmployeeComponentStartUnique || $addEmployeePeriodIndex || $addComponentPeriodIndex) {
            Schema::table(self::TABLE, function (Blueprint $table) use (
                $addEmployeeComponentStartUnique,
                $addEmployeePeriodIndex,
                $addComponentPeriodIndex,
            ): void {
                if ($addEmployeeComponentStartUnique) {
                    $table->unique(
                        ['employee_id', 'payroll_component_id', 'effective_from'],
                        'employee_payroll_components_employee_component_start_unique',
                    );
                }

                if ($addEmployeePeriodIndex) {
                    $table->index(
                        ['employee_id', 'effective_from', 'effective_until'],
                        'employee_payroll_components_employee_period_idx',
                    );
                }

                if ($addComponentPeriodIndex) {
                    $table->index(
                        ['payroll_component_id', 'effective_from', 'effective_until'],
                        'employee_payroll_components_component_period_idx',
                    );
                }
            });
        }

        $dropEmployeeComponentUnique = Schema::hasIndex(
            self::TABLE,
            'epc_employee_component_unique',
        );
        $dropComponentIndex = Schema::hasIndex(self::TABLE, 'epc_component_idx');

        if ($dropEmployeeComponentUnique || $dropComponentIndex) {
            Schema::table(self::TABLE, function (Blueprint $table) use (
                $dropEmployeeComponentUnique,
                $dropComponentIndex,
            ): void {
                if ($dropEmployeeComponentUnique) {
                    $table->dropUnique('epc_employee_component_unique');
                }

                if ($dropComponentIndex) {
                    $table->dropIndex('epc_component_idx');
                }
            });
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->createSqliteOriginalValidationTriggers();

            return;
        }

        if (! $this->isMySqlFamily() || $this->hasCheckConstraint(self::EFFECTIVE_PERIOD_CHECK)) {
            return;
        }

        DB::statement(<<<'SQL'
            ALTER TABLE employee_payroll_components
            ADD CONSTRAINT employee_payroll_components_effective_period_check
            CHECK (effective_until IS NULL OR effective_until > effective_from)
        SQL);
    }

    private function ensureTableIsSafeToSimplify(): void
    {
        $hasDuplicates = DB::table(self::TABLE)
            ->select('employee_id', 'payroll_component_id')
            ->groupBy('employee_id', 'payroll_component_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicates) {
            throw new RuntimeException(
                'Simplifikasi dibatalkan karena terdapat duplikasi pasangan employee dan komponen Payroll.',
            );
        }

        if (DB::table(self::TABLE)->exists()) {
            throw new RuntimeException(
                'Simplifikasi dibatalkan karena tabel konfigurasi Payroll masih berisi data dan effective date akan kehilangan informasi.',
            );
        }
    }

    private function dropEffectivePeriodValidation(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            $this->dropSqliteValidationTriggers();

            return;
        }

        if (! $this->isMySqlFamily() || ! $this->hasCheckConstraint(self::EFFECTIVE_PERIOD_CHECK)) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement(<<<'SQL'
                ALTER TABLE employee_payroll_components
                DROP CONSTRAINT employee_payroll_components_effective_period_check
            SQL);

            return;
        }

        DB::statement(<<<'SQL'
            ALTER TABLE employee_payroll_components
            DROP CHECK employee_payroll_components_effective_period_check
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

    private function hasCheckConstraint(string $constraintName): bool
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
            [DB::connection()->getDatabaseName(), self::TABLE, $constraintName],
        ) !== null;
    }

    private function dropSqliteValidationTriggers(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS employee_payroll_components_validate_insert');
        DB::statement('DROP TRIGGER IF EXISTS employee_payroll_components_validate_update');
    }

    private function createSqliteNonnegativeTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE TRIGGER employee_payroll_components_validate_insert
            BEFORE INSERT ON employee_payroll_components
            WHEN NEW.rate < 0
                OR NEW.fixed_amount < 0
                OR NEW.default_quantity < 0
            BEGIN
                SELECT RAISE(ABORT, 'Invalid employee payroll component values');
            END
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER employee_payroll_components_validate_update
            BEFORE UPDATE ON employee_payroll_components
            WHEN NEW.rate < 0
                OR NEW.fixed_amount < 0
                OR NEW.default_quantity < 0
            BEGIN
                SELECT RAISE(ABORT, 'Invalid employee payroll component values');
            END
        SQL);
    }

    private function createSqliteOriginalValidationTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE TRIGGER employee_payroll_components_validate_insert
            BEFORE INSERT ON employee_payroll_components
            WHEN NEW.rate < 0
                OR NEW.fixed_amount < 0
                OR NEW.default_quantity < 0
                OR (NEW.effective_until IS NOT NULL AND NEW.effective_until <= NEW.effective_from)
            BEGIN
                SELECT RAISE(ABORT, 'Invalid employee payroll component values');
            END
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER employee_payroll_components_validate_update
            BEFORE UPDATE ON employee_payroll_components
            WHEN NEW.rate < 0
                OR NEW.fixed_amount < 0
                OR NEW.default_quantity < 0
                OR (NEW.effective_until IS NOT NULL AND NEW.effective_until <= NEW.effective_from)
            BEGIN
                SELECT RAISE(ABORT, 'Invalid employee payroll component values');
            END
        SQL);
    }
};
