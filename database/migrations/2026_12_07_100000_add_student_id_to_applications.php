<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The student an application admitted, held on the application itself.
 *
 * Until now the only link was students.registration_no, which names ONE
 * application. A graduate who applies again for another programme stays the
 * same student (one person, one login, several programmes), so their second
 * application cannot be found through that column: it already names the first.
 * This column is written when an application is converted - for a new student
 * and a returning one alike - and read before the registration_no fallback
 * (Application::admittedStudent()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            if (!Schema::hasColumn('applications', 'student_id')) {
                $table->unsignedBigInteger('student_id')->nullable()->after('applicant_id')->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            if (Schema::hasColumn('applications', 'student_id')) {
                $table->dropIndex(['student_id']);
                $table->dropColumn('student_id');
            }
        });
    }
};
