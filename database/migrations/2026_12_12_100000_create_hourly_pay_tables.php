<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paying staff by the hour from the hours on their signed claim forms.
 *
 * hourly_rates is the school's rate card: a rate, and the conditions it
 * applies under (a staff member, a programme, a level, a year of study, an
 * activity), each optional. payroll_hour_lines are the hours a payroll pays,
 * one line per course and activity, with the rate that was used.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('hourly_rates')) {
            Schema::create('hourly_rates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->unsignedBigInteger('degree_type_id')->nullable();
                $table->unsignedBigInteger('program_id')->nullable();
                $table->unsignedTinyInteger('study_year')->nullable();
                $table->string('activity', 30)->nullable();
                $table->decimal('rate', 12, 2);
                $table->date('effective_from')->nullable();
                $table->string('note', 255)->nullable();
                $table->boolean('status')->default(true);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('payroll_hour_lines')) {
            Schema::create('payroll_hour_lines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('payroll_id')->index();
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->unsignedBigInteger('program_id')->nullable();
                $table->string('activity', 30);
                $table->decimal('quantity', 8, 2);
                $table->decimal('rate', 12, 2);
                $table->decimal('amount', 14, 2);
                $table->string('rate_source', 20);
                $table->unsignedBigInteger('hourly_rate_id')->nullable();
                $table->decimal('card_rate', 12, 2)->nullable();
                $table->string('note', 255)->nullable();
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();

                $table->foreign('payroll_id')->references('id')->on('payrolls')->onDelete('cascade');
            });
        }

        if (!Schema::hasColumn('payrolls', 'claim_reference')) {
            Schema::table('payrolls', function (Blueprint $table) {
                $table->string('claim_reference', 100)->nullable()->after('hours_worked');
            });
        }

        if (Schema::hasTable('payroll_settings') && !Schema::hasColumn('payroll_settings', 'hours_warning_threshold')) {
            Schema::table('payroll_settings', function (Blueprint $table) {
                $table->unsignedSmallInteger('hours_warning_threshold')->nullable()->default(120);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payroll_settings') && Schema::hasColumn('payroll_settings', 'hours_warning_threshold')) {
            Schema::table('payroll_settings', fn (Blueprint $table) => $table->dropColumn('hours_warning_threshold'));
        }
        if (Schema::hasColumn('payrolls', 'claim_reference')) {
            Schema::table('payrolls', fn (Blueprint $table) => $table->dropColumn('claim_reference'));
        }
        Schema::dropIfExists('payroll_hour_lines');
        Schema::dropIfExists('hourly_rates');
    }
};
