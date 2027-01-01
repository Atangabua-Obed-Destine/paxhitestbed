<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Items given out to sell, for a ceremony: who took what, what came back, and
 * what they still have to hand over. The money itself is an ordinary shop
 * receipt, so the till and the accounts need nothing new.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_events', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->date('held_on');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('shop_sheets', function (Blueprint $table) {
            $table->id();
            // The form's own number: a button pressed twice makes one sheet.
            $table->string('once', 40)->unique();
            $table->unsignedBigInteger('event_id')->index();
            $table->unsignedBigInteger('place_id');
            // student | staff | other
            $table->string('holder_type', 10);
            $table->unsignedBigInteger('holder_id')->nullable();
            $table->string('holder_name', 150)->nullable();
            $table->string('holder_phone', 30)->nullable();
            $table->date('due_on')->index();
            $table->string('note', 250)->nullable();
            // out | owes | done, and what is still to be accounted for: both worked out by Sheet::settle().
            $table->string('state', 10)->default('out')->index();
            $table->decimal('owed', 15, 2)->default(0);
            $table->unsignedBigInteger('given_by');
            // When the keeper said that what did not come back was sold.
            $table->dateTime('counted_at')->nullable()->index();
            $table->unsignedBigInteger('counted_by')->nullable();
            $table->decimal('waived', 15, 2)->default(0);
            $table->string('waive_reason', 250)->nullable();
            $table->unsignedBigInteger('waived_by')->nullable();
            $table->dateTime('waived_at')->nullable();
            $table->timestamps();
            $table->index(['holder_type', 'holder_id']);
        });

        Schema::create('shop_sheet_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sheet_id');
            $table->unsignedBigInteger('supply_item_id')->index();
            $table->string('name', 200);
            $table->decimal('price', 15, 2);
            $table->unsignedInteger('given');
            $table->unsignedInteger('back')->default(0);
            $table->unsignedInteger('damaged')->default(0);
            $table->unsignedInteger('free')->default(0);
            $table->timestamps();
            $table->unique(['sheet_id', 'supply_item_id']);
        });

        // Each time something is counted back. A mistake is undone, never erased.
        Schema::create('shop_sheet_backs', function (Blueprint $table) {
            $table->id();
            $table->string('once', 40)->index();
            $table->unsignedBigInteger('sheet_id')->index();
            $table->unsignedBigInteger('sheet_line_id');
            $table->unsignedInteger('back')->default(0);
            $table->unsignedInteger('damaged')->default(0);
            $table->unsignedInteger('free')->default(0);
            $table->string('reason', 250)->nullable();
            $table->unsignedBigInteger('done_by');
            $table->dateTime('undone_at')->nullable();
            $table->unsignedBigInteger('undone_by')->nullable();
            $table->timestamps();
        });

        Schema::table('shop_sale_lines', function (Blueprint $table) {
            // Money handed in for a sheet.
            $table->unsignedBigInteger('sheet_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('shop_sale_lines', fn (Blueprint $t) => $t->dropColumn('sheet_id'));
        foreach (['shop_sheet_backs', 'shop_sheet_lines', 'shop_sheets', 'shop_events'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
