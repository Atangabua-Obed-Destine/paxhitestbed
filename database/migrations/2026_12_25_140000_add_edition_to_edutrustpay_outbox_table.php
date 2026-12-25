<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which version of the reporting figures each item was built with.
 *
 * Reports sent before counted what students owe twice. What is owed is not part
 * of what makes a month look changed, so on its own that correction would never
 * reach the console for a month whose books are closed. Reports with nothing
 * here are compared whole, once (EdutrustPayOutbox::EDITION).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('edutrustpay_outbox', 'edition')) {
            Schema::table('edutrustpay_outbox', function (Blueprint $table) {
                $table->unsignedSmallInteger('edition')->nullable()->after('sequence');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('edutrustpay_outbox', 'edition')) {
            Schema::table('edutrustpay_outbox', fn (Blueprint $table) => $table->dropColumn('edition'));
        }
    }
};
