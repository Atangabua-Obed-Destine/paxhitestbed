<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data migration, phase 2: results and graduations.
 *
 * - subject_markings.source / migration_batch_id: a course result copied in
 *   from the school's old records, and the mark sheet it came on. Migrated
 *   results are never rebuilt from exam-by-exam marks (they have none).
 * - migration_batches: a mark sheet is one programme x year x semester, with
 *   the scale its marks were written on (out of 20 or 100).
 * - student_graduations: one row per graduation from a programme - year,
 *   CGPA as printed and as computed, class of degree, certificate number.
 *   Written by the migration and by Student > Course Graduation. Until now a
 *   graduation left no record beyond a status, and nothing per programme.
 * - certificates.program_id: a certificate is for one programme.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subject_markings', function (Blueprint $table) {
            if (!Schema::hasColumn('subject_markings', 'source')) {
                $table->string('source', 20)->nullable()->index();
            }
            if (!Schema::hasColumn('subject_markings', 'migration_batch_id')) {
                $table->unsignedBigInteger('migration_batch_id')->nullable()->index();
            }
        });

        Schema::table('migration_batches', function (Blueprint $table) {
            if (!Schema::hasColumn('migration_batches', 'program_id')) {
                $table->unsignedInteger('program_id')->nullable()->after('status');
            }
            if (!Schema::hasColumn('migration_batches', 'session_id')) {
                $table->unsignedInteger('session_id')->nullable()->after('program_id');
            }
            if (!Schema::hasColumn('migration_batches', 'semester_id')) {
                $table->unsignedInteger('semester_id')->nullable()->after('session_id');
            }
            if (!Schema::hasColumn('migration_batches', 'out_of')) {
                $table->unsignedSmallInteger('out_of')->nullable()->after('semester_id');
            }
        });

        if (!Schema::hasTable('student_graduations')) {
            Schema::create('student_graduations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('student_id');
                $table->unsignedInteger('program_id');
                $table->string('matricule', 50)->nullable();
                $table->string('graduation_year', 10);
                $table->date('graduated_on')->nullable();
                $table->decimal('cgpa_printed', 4, 2)->nullable();
                $table->decimal('cgpa_computed', 4, 2)->nullable();
                $table->decimal('credits_earned', 6, 2)->nullable();
                $table->string('class_of_degree', 100)->nullable();
                $table->string('certificate_number', 100)->nullable();
                $table->string('source', 30)->default('course_graduation'); // course_graduation, migrated
                $table->unsignedBigInteger('migration_batch_id')->nullable()->index();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['student_id', 'program_id']);
                $table->index('certificate_number');
            });
        }

        if (!Schema::hasColumn('certificates', 'program_id')) {
            Schema::table('certificates', function (Blueprint $table) {
                $table->unsignedInteger('program_id')->nullable()->after('student_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('certificates', 'program_id')) {
            Schema::table('certificates', function (Blueprint $table) {
                $table->dropColumn('program_id');
            });
        }
        Schema::dropIfExists('student_graduations');
        Schema::table('migration_batches', function (Blueprint $table) {
            foreach (['out_of', 'semester_id', 'session_id', 'program_id'] as $column) {
                if (Schema::hasColumn('migration_batches', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
        Schema::table('subject_markings', function (Blueprint $table) {
            foreach (['migration_batch_id', 'source'] as $column) {
                if (Schema::hasColumn('subject_markings', $column)) {
                    $table->dropIndex([$column]);
                    $table->dropColumn($column);
                }
            }
        });
    }
};
