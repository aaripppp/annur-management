<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FORM_REGISTRATION_NAME = 'Formulir Pendaftaran';

    private const LAST_YEAR_ARREARS_NAME = 'Tagihan Tahun Lalu';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $formRegistrationIds = DB::table('payment_types')
            ->where('name', self::FORM_REGISTRATION_NAME)
            ->pluck('id');
        $lastYearArrearsIds = DB::table('payment_types')
            ->where('name', self::LAST_YEAR_ARREARS_NAME)
            ->pluck('id');

        if ($formRegistrationIds->count() > 1 || $lastYearArrearsIds->count() > 1) {
            throw new RuntimeException('Payment type kandidat system_key tidak unik. DDL dibatalkan.');
        }

        Schema::table('payment_types', function (Blueprint $table) {
            $table->string('system_key', 100)->nullable()->unique()->after('name');
        });

        if ($formRegistrationIds->count() === 1) {
            DB::table('payment_types')
                ->where('id', $formRegistrationIds->first())
                ->update(['system_key' => 'FORMULIR_PENDAFTARAN']);
        }

        if ($lastYearArrearsIds->count() === 1) {
            DB::table('payment_types')
                ->where('id', $lastYearArrearsIds->first())
                ->update(['system_key' => 'TAGIHAN_TAHUN_LALU']);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payment_types', function (Blueprint $table) {
            $table->dropUnique(['system_key']);
            $table->dropColumn('system_key');
        });
    }
};
