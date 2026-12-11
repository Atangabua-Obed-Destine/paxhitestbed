<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the senate decided for one student at a meeting (a student flagged by
 * their academic standing): continue carrying over the failed courses, with a
 * warning, on probation, dismissal confirmed, or deferred. Students do not
 * repeat a year; they carry over the courses they failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('senate_student_decisions')) {
            return;
        }
        Schema::create('senate_student_decisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('senate_deliberation_id');
            $table->unsignedBigInteger('student_enroll_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('program_id')->nullable();
            $table->string('standing', 40)->nullable(); // the standing the senate looked at
            $table->decimal('gpa', 4, 2)->nullable();
            $table->string('decision', 32);
            $table->text('note')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamps();

            $table->unique(['senate_deliberation_id', 'student_enroll_id'], 'senate_student_unique');
            $table->index('student_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('senate_student_decisions');
    }
};
