<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A course taught without a class hour (an internship, a clinical placement):
 * only such a course can be given a lecturer from the Marks deadlines screen.
 * Every other course gets its lecturer from the timetable.
 */
return new class extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('subjects', 'no_class_hour')) {
            Schema::table('subjects', function (Blueprint $table) {
                $table->boolean('no_class_hour')->default(false)->after('class_type');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('subjects', 'no_class_hour')) {
            Schema::table('subjects', function (Blueprint $table) {
                $table->dropColumn('no_class_hour');
            });
        }
    }
};
