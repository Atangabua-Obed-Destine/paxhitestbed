<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Whether staff paid by the hour are taxed. On by default, as it was before. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('payroll_settings', 'tax_hourly_staff')) {
            Schema::table('payroll_settings', function (Blueprint $table) {
                $table->boolean('tax_hourly_staff')->default(true)->after('hours_warning_threshold');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payroll_settings', 'tax_hourly_staff')) {
            Schema::table('payroll_settings', function (Blueprint $table) {
                $table->dropColumn('tax_hourly_staff');
            });
        }
    }
};
