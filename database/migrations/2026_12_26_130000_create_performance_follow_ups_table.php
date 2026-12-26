<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the school decided to do about a student, a course or a lecturer after looking at the marks. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->string('about', 10);                       // student, course, lecturer
            $table->unsignedBigInteger('student_id')->nullable();
            $table->unsignedBigInteger('program_id')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable(); // the lecturer it is about
            $table->unsignedBigInteger('session_id');
            $table->string('period', 3);                       // 1, 2, y, r1, r2 as in App\Services\Academic\Performance
            $table->string('stage', 8);                        // ca, final, result
            $table->string('action', 20);
            $table->text('reason')->nullable();                // what the figures said that day
            $table->decimal('figure', 5, 2)->nullable();       // the average that day, to compare with later
            $table->text('note')->nullable();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->date('due_on')->nullable();
            $table->string('status', 10)->default('open');     // open, done, dropped
            $table->text('outcome')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['assigned_to', 'status']);
            $table->index(['session_id', 'period', 'status']);
            $table->index('student_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_follow_ups');
    }
};
