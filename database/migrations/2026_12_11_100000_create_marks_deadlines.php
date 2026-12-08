<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * By when lecturers must have submitted their marks, and marks kept as a draft.
 *
 * - marks_deadlines: one date per academic session, semester type and exam type
 *   (First Semester CA, First Semester Final Exam, ...). No row, no deadline.
 * - marks_deadline_extensions: a later date for one lecturer, for one course or
 *   (subject_id null) for all their courses.
 * - marks_reminders: who was reminded and when, so the office does not ask twice.
 * - exam_mark_drafts: marks a lecturer has typed but not submitted. They are
 *   kept apart from exams.achieve_marks on purpose: every result, publishing
 *   and senate screen reads that column, and a draft is not a result.
 *
 * The permission, marks-deadline-manage, comes from MarksDeadlinePermissionSeeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('marks_deadlines')) {
            Schema::create('marks_deadlines', function (Blueprint $table) {
                $table->id();
                // Unsigned integers, not foreignId()'s bigint: they must match
                // sessions.id and exam_types.id or the foreign keys are refused.
                $table->unsignedInteger('session_id');
                $table->unsignedTinyInteger('semester_type'); // 1 = First, 2 = Second
                $table->unsignedInteger('exam_type_id');
                $table->dateTime('closes_at');
                $table->string('note')->nullable();
                $table->unsignedBigInteger('set_by')->nullable();
                $table->timestamps();

                $table->unique(['session_id', 'semester_type', 'exam_type_id'], 'marks_deadlines_unique');
                $table->foreign('session_id')->references('id')->on('sessions')->cascadeOnDelete();
                $table->foreign('exam_type_id')->references('id')->on('exam_types')->cascadeOnDelete();
            });
        }

        if (!Schema::hasTable('marks_deadline_extensions')) {
            Schema::create('marks_deadline_extensions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('marks_deadline_id')->constrained('marks_deadlines')->cascadeOnDelete();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('subject_id')->nullable()->comment('Null: all the lecturer\'s courses');
                $table->dateTime('closes_at');
                $table->string('reason');
                $table->unsignedBigInteger('granted_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('marks_reminders')) {
            Schema::create('marks_reminders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('marks_deadline_id')->constrained('marks_deadlines')->cascadeOnDelete();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('sent_by')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['marks_deadline_id', 'user_id']);
            });
        }

        if (!Schema::hasTable('exam_mark_drafts')) {
            Schema::create('exam_mark_drafts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('exam_id')->unique();
                $table->decimal('mark', 8, 2)->nullable();
                $table->text('note')->nullable();
                $table->json('attendance')->nullable()->comment('Absences typed on a CA sheet: {absences, start, end, total}');
                $table->unsignedBigInteger('saved_by')->nullable();
                $table->timestamps();
                $table->foreign('exam_id')->references('id')->on('exams')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_mark_drafts');
        Schema::dropIfExists('marks_reminders');
        Schema::dropIfExists('marks_deadline_extensions');
        Schema::dropIfExists('marks_deadlines');
        Permission::where('name', 'marks-deadline-manage')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
