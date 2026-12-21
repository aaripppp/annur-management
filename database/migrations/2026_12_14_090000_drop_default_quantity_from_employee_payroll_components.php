<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'employee_payroll_components';

    private const COLUMN = 'default_quantity';

    private const NONNEGATIVE_CHECK = 'employee_payroll_components_nonnegative_values_check';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            throw new RuntimeException('Tabel employee_payroll_components tidak ditemukan.');
        }

        if (! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        if (DB::table(self::TABLE)->whereNotNull(self::COLUMN)->exists()) {
            throw new RuntimeException(
                'Penghapusan default_quantity dibatalkan karena masih ada nilai quantity tersimpan. Bersihkan data tersebut terlebih dahulu.',
            );
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->dropSqliteTriggers();

            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropColumn(self::COLUMN);
            });

            $this->createSqliteTriggers(includeDefaultQuantity: false);

            return;
        }

        $this->dropNonnegativeCheck();

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropColumn(self::COLUMN);
        });

        $this->addNonnegativeCheck(includeDefaultQuantity: false);
    }

    /**
     * Reverse the migrations.
     *
     * Nilai default_quantity yang pernah dihapus tidak dikembalikan; kolom
     * dibuat ulang sebagai nullable dan seluruh baris lama berisi NULL.
     */
    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->dropSqliteTriggers();

            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->decimal(self::COLUMN, 12, 2)->nullable();
            });

            $this->createSqliteTriggers(includeDefaultQuantity: true);

            return;
        }

        $this->dropNonnegativeCheck();

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->decimal(self::COLUMN, 12, 2)->nullable();
        });

        $this->addNonnegativeCheck(includeDefaultQuantity: true);
    }

    private function dropSqliteTriggers(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS employee_payroll_components_validate_insert');
        DB::statement('DROP TRIGGER IF EXISTS employee_payroll_components_validate_update');
    }

    private function createSqliteTriggers(bool $includeDefaultQuantity): void
    {
        $quantityCondition = $includeDefaultQuantity ? "\n                OR NEW.default_quantity < 0" : '';

        DB::statement(<<<SQL
            CREATE TRIGGER employee_payroll_components_validate_insert
            BEFORE INSERT ON employee_payroll_components
            WHEN NEW.rate < 0
                OR NEW.fixed_amount < 0{$quantityCondition}
            BEGIN
                SELECT RAISE(ABORT, 'Invalid employee payroll component values');
            END
        SQL);
        DB::statement(<<<SQL
            CREATE TRIGGER employee_payroll_components_validate_update
            BEFORE UPDATE ON employee_payroll_components
            WHEN NEW.rate < 0
                OR NEW.fixed_amount < 0{$quantityCondition}
            BEGIN
                SELECT RAISE(ABORT, 'Invalid employee payroll component values');
            END
        SQL);
    }

    private function dropNonnegativeCheck(): void
    {
        if (! $this->isMySqlFamily() || ! $this->hasCheckConstraint(self::NONNEGATIVE_CHECK)) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement('ALTER TABLE '.self::TABLE.' DROP CONSTRAINT '.self::NONNEGATIVE_CHECK);

            return;
        }

        DB::statement('ALTER TABLE '.self::TABLE.' DROP CHECK '.self::NONNEGATIVE_CHECK);
    }

    private function addNonnegativeCheck(bool $includeDefaultQuantity): void
    {
        if (! $this->isMySqlFamily()) {
            return;
        }

        $quantityCheck = $includeDefaultQuantity
            ? "\n                AND (default_quantity IS NULL OR default_quantity >= 0)"
            : '';

        DB::statement(<<<SQL
            ALTER TABLE employee_payroll_components
            ADD CONSTRAINT employee_payroll_components_nonnegative_values_check
            CHECK (
                (rate IS NULL OR rate >= 0)
                AND (fixed_amount IS NULL OR fixed_amount >= 0){$quantityCheck}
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
};
