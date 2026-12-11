<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Duties a member of staff does for courses that are not their own: the
 * records office typing marks from paper mark sheets, someone filling the
 * student exam codes, taking exam or class attendance. Each row is one duty
 * over one faculty, programme or course (App\Services\Academic\StaffDuties).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_duties', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('duty', 32);                 // marks | exam_codes | exam_attendance | class_attendance
            $table->string('scope_type', 16);           // faculty | program | subject
            $table->unsignedBigInteger('scope_id');
            // marks only: may the course's own lecturer still type marks?
            $table->boolean('lecturer_keeps_entry')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'duty', 'scope_type', 'scope_id'], 'staff_duty_unique');
            $table->index(['duty', 'scope_type', 'scope_id'], 'staff_duty_scope_idx');
        });

        Schema::table('marks_deadlines', function (Blueprint $table) {
            // the records office types the paper mark sheets handed in by the deadline
            $table->unsignedSmallInteger('office_extra_days')->default(7)->after('closes_at');
        });
    }

    public function down(): void
    {
        Schema::table('marks_deadlines', function (Blueprint $table) {
            $table->dropColumn('office_extra_days');
        });
        Schema::dropIfExists('staff_duties');
    }
};
