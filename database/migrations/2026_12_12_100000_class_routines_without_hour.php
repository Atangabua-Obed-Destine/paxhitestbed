<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A lecturer can be assigned to a course that has no class hour (an
 * internship): a class_routines row with no day, times or room. The timetable
 * leaves such rows out, see App\Models\ClassRoutine.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE class_routines MODIFY room_id INT UNSIGNED NULL, MODIFY start_time TIME NULL, MODIFY end_time TIME NULL, MODIFY `day` TINYINT NULL');
    }

    public function down(): void
    {
        DB::table('class_routines')->whereNull('day')->delete();
        DB::statement('ALTER TABLE class_routines MODIFY room_id INT UNSIGNED NOT NULL, MODIFY start_time TIME NOT NULL, MODIFY end_time TIME NOT NULL, MODIFY `day` TINYINT NOT NULL');
    }
};
