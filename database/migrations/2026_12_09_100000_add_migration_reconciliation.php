<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data migration, phase 4: reconciliation, the sign-off gate before go-live.
 *
 * migration_checks holds what the Registrar adds to the report, one row per
 * thing checked:
 *   count       the school's own figure for a count (students of a programme
 *               by status, graduates of a programme in a year)
 *   gpa, cgpa   why a computed GPA differs from the printed one
 *   course      why a failed course off the programme's list is left as it is
 *   sample      a transcript compared side by side with the old one
 *
 * migration_signoffs records each sign-off with the figures it approved, so
 * the page can tell when something changed after it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('migration_checks')) {
            Schema::create('migration_checks', function (Blueprint $table) {
                $table->id();
                $table->string('kind', 20);
                $table->string('key', 191);
                $table->decimal('expected', 12, 2)->nullable();
                $table->string('outcome', 20)->nullable();
                $table->text('note')->nullable();
                $table->unsignedBigInteger('checked_by')->nullable();
                $table->timestamp('checked_at')->nullable();
                $table->timestamps();
                $table->unique(['kind', 'key']);
            });
        }

        if (!Schema::hasTable('migration_signoffs')) {
            Schema::create('migration_signoffs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('signed_by')->nullable();
                $table->text('note')->nullable();
                $table->json('figures')->nullable();
                $table->string('fingerprint', 64);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_signoffs');
        Schema::dropIfExists('migration_checks');
    }
};
