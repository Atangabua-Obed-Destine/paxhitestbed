<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The registry's evaluation of a transfer student's previous studies: one row
 * per course of OUR programme that comes before the semester they enter.
 *
 * "credited" - matched to a course they passed at the old school; the old
 *              mark (turned into marks out of 100) stands on the transcript
 *              and counts in the GPA, and the course is treated as validated.
 * "owed"     - no match; the student takes it here like a carry-over.
 *
 * The older transfer_creadits table is left as it is: nothing ever read it and
 * it is empty on every installation.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('transfer_credits')) {
            return;
        }

        Schema::create('transfer_credits', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('student_id')->unsigned();
            $table->bigInteger('student_transfer_id')->unsigned()->nullable();
            $table->integer('program_id')->unsigned();
            $table->integer('semester_id')->unsigned();
            $table->bigInteger('subject_id')->unsigned();
            $table->string('decision', 16);
            $table->string('source_code', 60)->nullable();
            $table->string('source_title', 191)->nullable();
            $table->decimal('source_mark', 6, 2)->nullable();
            $table->unsignedSmallInteger('source_scale')->nullable();
            $table->decimal('marks', 5, 2)->nullable();
            $table->text('note')->nullable();
            $table->bigInteger('created_by')->unsigned()->nullable();
            $table->bigInteger('updated_by')->unsigned()->nullable();
            $table->timestamps();

            $table->unique(['student_id', 'program_id', 'subject_id'], 'transfer_credits_student_course');
            $table->foreign('student_id')->references('id')->on('students')->onDelete('cascade');
            $table->foreign('student_transfer_id')->references('id')->on('student_transfers')->onDelete('set null');
            $table->foreign('program_id')->references('id')->on('programs')->onDelete('cascade');
            $table->foreign('semester_id')->references('id')->on('semesters')->onDelete('cascade');
            $table->foreign('subject_id')->references('id')->on('subjects')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfer_credits');
    }
};
