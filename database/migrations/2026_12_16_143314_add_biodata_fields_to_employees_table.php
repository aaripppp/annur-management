<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->text('national_id_number')->nullable();
            $table->char('national_id_hash', 64)->nullable()->unique();
            $table->string('gender', 20)->nullable();
            $table->string('birth_place', 100)->nullable();
            $table->date('birth_date')->nullable();
            $table->string('employment_status', 30)->nullable();
            $table->string('education_level', 50)->nullable();
            $table->string('education_major', 150)->nullable();
            $table->string('marital_status', 30)->nullable();
            $table->text('spouse_name')->nullable();
            $table->unsignedSmallInteger('children_count')->nullable();
            $table->text('personal_phone')->nullable();
            $table->text('personal_email')->nullable();
            $table->text('domicile_address')->nullable();
            $table->text('emergency_phone')->nullable();
            $table->text('emergency_contact_name')->nullable();
            $table->string('emergency_contact_relationship', 50)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['national_id_hash']);
            $table->dropColumn([
                'national_id_number',
                'national_id_hash',
                'gender',
                'birth_place',
                'birth_date',
                'employment_status',
                'education_level',
                'education_major',
                'marital_status',
                'spouse_name',
                'children_count',
                'personal_phone',
                'personal_email',
                'domicile_address',
                'emergency_phone',
                'emergency_contact_name',
                'emergency_contact_relationship',
            ]);
        });
    }
};
