<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The deduction the payroll screen's "Net to pay" box writes: the part of a
 * fixed salary the school and the staff member have agreed is not paid for
 * now. CNPS and the taxes are still worked out on the full salary.
 */
return new class extends Migration
{
    private const TITLE = 'Agreed salary reduction';

    public function up(): void
    {
        if (DB::table('deduction_types')->where('title', self::TITLE)->exists()) {
            return;
        }

        DB::table('deduction_types')->insert([
            'title' => self::TITLE,
            'description' => 'The part of the salary not paid for now, by agreement. CNPS and taxes stay worked out on the full salary.',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Left in place: payrolls may already carry this title.
    }
};
