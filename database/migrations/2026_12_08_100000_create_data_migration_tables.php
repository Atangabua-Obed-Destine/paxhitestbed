<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data migration, phase 1: bringing a school's existing students in.
 *
 * - sessions.is_recorded: an academic year from before the system, copied in.
 *   Never the current year; it holds past enrolments and results, bills no
 *   fees and opens nothing (App\Services\Migration\RecordedYears).
 * - migration_batches: one row per upload - who sent which file, what it
 *   created, and whether it was withdrawn. Every record an upload creates
 *   carries its batch, so an upload can be undone as a whole.
 * - students.email becomes optional. Many students of an older school have no
 *   address of their own, and a placeholder would collide on the unique index
 *   (MySQL allows any number of NULLs under a unique key).
 * - students.left_year / left_reason: for students who left without finishing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('sessions', 'is_recorded')) {
            Schema::table('sessions', function (Blueprint $table) {
                $table->boolean('is_recorded')->default(false)->after('current');
            });
        }

        if (!Schema::hasTable('migration_batches')) {
            Schema::create('migration_batches', function (Blueprint $table) {
                $table->id();
                $table->string('type', 30);              // students, marks, graduations, balances
                $table->string('status', 20)->default('imported'); // imported, verified, withdrawn
                $table->string('file_name', 191)->nullable();
                $table->string('stored_path', 191)->nullable();
                $table->json('summary')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('verified_by')->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->unsignedBigInteger('withdrawn_by')->nullable();
                $table->timestamp('withdrawn_at')->nullable();
                $table->string('withdraw_reason', 500)->nullable();
                $table->timestamps();
                $table->index(['type', 'status']);
            });
        }

        foreach (['students', 'student_enrolls'] as $tableName) {
            if (!Schema::hasColumn($tableName, 'migration_batch_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unsignedBigInteger('migration_batch_id')->nullable()->index();
                });
            }
        }

        Schema::table('students', function (Blueprint $table) {
            $table->string('email', 191)->nullable()->change();
        });

        Schema::table('students', function (Blueprint $table) {
            if (!Schema::hasColumn('students', 'left_year')) {
                $table->string('left_year', 10)->nullable()->after('status');
            }
            if (!Schema::hasColumn('students', 'left_reason')) {
                $table->string('left_reason', 191)->nullable()->after('left_year');
            }
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            foreach (['left_reason', 'left_year'] as $column) {
                if (Schema::hasColumn('students', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        // Only safe while no student is without an address.
        if (!DB::table('students')->whereNull('email')->exists()) {
            Schema::table('students', function (Blueprint $table) {
                $table->string('email', 191)->nullable(false)->change();
            });
        }

        foreach (['students', 'student_enrolls'] as $tableName) {
            if (Schema::hasColumn($tableName, 'migration_batch_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropIndex(['migration_batch_id']);
                    $table->dropColumn('migration_batch_id');
                });
            }
        }

        Schema::dropIfExists('migration_batches');

        if (Schema::hasColumn('sessions', 'is_recorded')) {
            Schema::table('sessions', function (Blueprint $table) {
                $table->dropColumn('is_recorded');
            });
        }
    }
};
