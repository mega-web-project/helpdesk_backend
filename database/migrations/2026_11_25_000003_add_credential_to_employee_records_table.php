<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_records', function (Blueprint $table): void {
            $table->text('credential')->nullable()->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('employee_records', function (Blueprint $table): void {
            $table->dropColumn('credential');
        });
    }
};
