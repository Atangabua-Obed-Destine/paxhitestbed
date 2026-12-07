<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The applicant's own answer to "Have you studied here before?".
 *
 * A graduate applying again is found automatically by e-mail or by phone and
 * date of birth (App\Services\Admission\ReturningStudent). Neither survives a
 * new e-mail address and a new phone number, so the applicant is also asked,
 * the way universities that handle this well do (Worcester: "Have you studied
 * here before? If yes, your student number"; Cal State Apply: campus, student
 * ID if known, last year attended): the programme, the last year, the old
 * matricule if they still have it, and the name they used then.
 *
 * It is a claim, not proof. Staff see whether it matches a record - the
 * matricule is checked against the name and date of birth - and decide.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            if (!Schema::hasColumn('applications', 'studied_here_before')) {
                $table->boolean('studied_here_before')->default(false)->after('previous_school');
            }
            if (!Schema::hasColumn('applications', 'former_matricule')) {
                $table->string('former_matricule', 40)->nullable()->after('studied_here_before');
            }
            if (!Schema::hasColumn('applications', 'former_programme')) {
                $table->string('former_programme', 191)->nullable()->after('former_matricule');
            }
            if (!Schema::hasColumn('applications', 'former_last_year')) {
                $table->string('former_last_year', 10)->nullable()->after('former_programme');
            }
            if (!Schema::hasColumn('applications', 'former_name')) {
                $table->string('former_name', 191)->nullable()->after('former_last_year');
            }
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            foreach (['former_name', 'former_last_year', 'former_programme', 'former_matricule', 'studied_here_before'] as $column) {
                if (Schema::hasColumn('applications', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
