<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Issued devices are also kept in the "Device Assets Register" Excel workbook.
     * These columns hold what that workbook records. Most holders there have no
     * service desk login, so employee_id becomes optional (employee_name holds
     * the name). The workbook gives only a year, and no condition for phones,
     * tablets or printers, so issue_date and condition become optional too.
     */
    public function up(): void
    {
        Schema::table('device_assignments', function (Blueprint $table): void {
            $table->uuid('employee_id')->nullable()->change();
            $table->date('issue_date')->nullable()->change();
            $table->string('condition')->nullable()->default('good')->change();

            $table->string('employee_name', 160)->nullable()->after('employee_id');
            $table->string('department', 120)->nullable()->after('employee_name');
            $table->string('position', 120)->nullable()->after('department');
            $table->string('device_type', 60)->nullable()->index()->after('serial_number');
            $table->string('model', 120)->nullable()->after('device_type');
            $table->unsignedInteger('quantity')->default(1)->after('model');
            $table->unsignedSmallInteger('year')->nullable()->after('issue_date');
            $table->string('duration', 60)->nullable()->after('year');
            $table->string('source', 16)->default('manual')->index();
            $table->string('source_sheet', 80)->nullable();
            $table->unsignedInteger('source_row')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('device_assignments', function (Blueprint $table): void {
            $table->dropIndex(['device_type']);
            $table->dropIndex(['source']);
            $table->dropColumn(['employee_name', 'department', 'position', 'device_type', 'model', 'quantity',
                'year', 'duration', 'source', 'source_sheet', 'source_row']);
        });
        // employee_id, issue_date and condition stay nullable: imported rows may lack them.
    }
};
