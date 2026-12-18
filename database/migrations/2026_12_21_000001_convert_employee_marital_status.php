<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('employees')
            ->whereIn('marital_status', ['divorced', 'widowed'])
            ->update(['marital_status' => 'single_parent']);
    }

    /**
     * Reverse the migrations.
     *
     * Intentionally non-reversible: divorced and widowed were merged into
     * single_parent and the original status cannot be recovered reliably.
     */
    public function down(): void
    {
        //
    }
};
