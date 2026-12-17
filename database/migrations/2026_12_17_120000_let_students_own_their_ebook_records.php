<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A book being read, a favourite and a review belong to a student or to a
 * member of staff. The staff column was compulsory, so a student could do none
 * of the three: opening a book to read it ended in an error page.
 */
return new class extends Migration
{
    private array $tables = ['e_book_readings', 'e_book_favorites', 'e_book_reviews'];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            DB::statement("ALTER TABLE `{$table}` MODIFY `user_id` BIGINT UNSIGNED NULL");

            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->unique(['student_id', 'e_book_id'], $table . '_student_book_unique');
            });
        }
    }

    public function down(): void
    {
        // The staff column stays optional: putting it back would mean deleting
        // the students' records.
        foreach ($this->tables as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->index('student_id', $table . '_student_id_plain');
                $t->dropUnique($table . '_student_book_unique');
            });
        }
    }
};
