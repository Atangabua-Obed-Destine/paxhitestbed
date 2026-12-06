<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An online application from a student transferring from another school: the
 * semester they ask to enter and the school they come from. On admission the
 * student is placed in that semester and goes to the credit evaluation
 * (App\Services\Academic\TransferCreditEvaluation).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            if (!Schema::hasColumn('applications', 'is_transfer')) {
                $table->boolean('is_transfer')->default(false)->after('program_id');
            }
            if (!Schema::hasColumn('applications', 'entry_semester_id')) {
                $table->unsignedInteger('entry_semester_id')->nullable()->after('is_transfer');
            }
            if (!Schema::hasColumn('applications', 'previous_school')) {
                $table->string('previous_school', 191)->nullable()->after('entry_semester_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            foreach (['previous_school', 'entry_semester_id', 'is_transfer'] as $column) {
                if (Schema::hasColumn('applications', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
