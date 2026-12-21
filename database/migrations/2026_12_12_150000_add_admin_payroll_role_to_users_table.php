<?php

use App\Models\User;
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
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', [
                User::ROLE_SUPER_ADMIN,
                User::ROLE_ADMIN,
                User::ROLE_TU_UNIT,
                User::ROLE_EMPLOYEE,
                User::ROLE_ADMIN_KEPEGAWAIAN,
                User::ROLE_ADMIN_PAYROLL,
            ])->default(User::ROLE_ADMIN)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('users')->where('role', User::ROLE_ADMIN_PAYROLL)->exists()) {
            throw new RuntimeException('Role Admin Payroll masih digunakan dan migration tidak dapat di-rollback dengan aman.');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', [
                User::ROLE_SUPER_ADMIN,
                User::ROLE_ADMIN,
                User::ROLE_TU_UNIT,
                User::ROLE_EMPLOYEE,
                User::ROLE_ADMIN_KEPEGAWAIAN,
            ])->default(User::ROLE_ADMIN)->change();
        });
    }
};
