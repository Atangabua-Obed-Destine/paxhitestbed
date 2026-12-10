<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A mark distribution can be for one programme of a shared course, and holds
 * from an academic year on. Every existing row stays as it was: all programmes
 * (program_id NULL), since the start (from_session_id NULL), so no result
 * changes. A later change starts a new row from its year, and the years
 * before keep the rule they were marked under.
 */
return new class extends Migration
{
    public function up()
    {
        foreach (['result_contributions', 'exam_type_contributions'] as $table) {
            if (!Schema::hasColumn($table, 'program_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->unsignedInteger('program_id')->nullable()->after('subject_id');
                    $t->unsignedInteger('from_session_id')->nullable()->after('program_id');
                });
            }
        }

        // keep an index starting with subject_id for its foreign key, then widen the unique keys
        $this->index('result_contributions', 'rc_subject_idx', ['subject_id']);
        $this->dropUnique('result_contributions', 'result_contributions_subject_id_status_unique');
        $this->unique('result_contributions', 'rc_subject_program_from_unique', ['subject_id', 'program_id', 'from_session_id', 'status']);

        $this->index('exam_type_contributions', 'etc_subject_idx', ['subject_id']);
        $this->dropUnique('exam_type_contributions', 'exam_type_contributions_subject_id_exam_type_id_unique');
        $this->unique('exam_type_contributions', 'etc_subject_type_program_from_unique', ['subject_id', 'exam_type_id', 'program_id', 'from_session_id']);
    }

    public function down()
    {
        // only safe while every row is still "all programmes, since the start"
        if (DB::table('result_contributions')->whereNotNull('program_id')->orWhereNotNull('from_session_id')->exists()
            || DB::table('exam_type_contributions')->whereNotNull('program_id')->orWhereNotNull('from_session_id')->exists()) {
            throw new RuntimeException('Mark distributions per programme or year exist: remove them before rolling back.');
        }
        $this->dropUnique('result_contributions', 'rc_subject_program_from_unique');
        $this->unique('result_contributions', 'result_contributions_subject_id_status_unique', ['subject_id', 'status']);
        $this->dropUnique('exam_type_contributions', 'etc_subject_type_program_from_unique');
        $this->unique('exam_type_contributions', 'exam_type_contributions_subject_id_exam_type_id_unique', ['subject_id', 'exam_type_id']);
        foreach (['result_contributions', 'exam_type_contributions'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['program_id', 'from_session_id']));
        }
    }

    private function has(string $table, string $name): bool
    {
        return collect(DB::select('SHOW INDEX FROM `' . $table . '`'))->contains('Key_name', $name);
    }

    private function index(string $table, string $name, array $cols): void
    {
        if (!$this->has($table, $name)) {
            Schema::table($table, fn (Blueprint $t) => $t->index($cols, $name));
        }
    }

    private function unique(string $table, string $name, array $cols): void
    {
        if (!$this->has($table, $name)) {
            Schema::table($table, fn (Blueprint $t) => $t->unique($cols, $name));
        }
    }

    private function dropUnique(string $table, string $name): void
    {
        if ($this->has($table, $name)) {
            Schema::table($table, fn (Blueprint $t) => $t->dropUnique($name));
        }
    }
};
