<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The school shop. What is sold is a supply like any other (one stock book),
 * with a price; an item with sizes is one shop_products row and one supply per
 * size. Money is taken into a till, and reaches the accounts once, when
 * somebody else receives the money of the closed till.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_products', function (Blueprint $table) {
            $table->id();
            $table->string('name', 110)->unique();
            $table->boolean('status')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::table('supply_items', function (Blueprint $table) {
            $table->unsignedBigInteger('shop_product_id')->nullable()->index();
            $table->string('size', 30)->nullable();
            $table->unsignedSmallInteger('size_order')->default(0);
            $table->decimal('sale_price', 15, 2)->nullable();
            $table->boolean('for_sale')->default(false);
        });

        Schema::create('shop_settings', function (Blueprint $table) {
            $table->id();
            // Where the money is filed in the accounts.
            $table->unsignedBigInteger('income_category_id')->nullable();
            $table->unsignedSmallInteger('return_days')->default(14);
            $table->string('receipt_note', 200)->nullable();
            $table->unsignedBigInteger('last_number')->default(0);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        // The one row, made here: two sellers on the first day must not each make their own.
        DB::table('shop_settings')->insert(['created_at' => now(), 'updated_at' => now()]);

        Schema::create('shop_tills', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->index();
            // The seller while it is open, empty after: one open till each.
            $table->unsignedBigInteger('open_for')->nullable()->unique();
            $table->unsignedBigInteger('place_id');
            // open | closed | received
            $table->string('state', 10)->default('open')->index();
            $table->dateTime('opened_at');
            $table->decimal('opening_change', 15, 2)->default(0);
            $table->dateTime('closed_at')->nullable();
            $table->decimal('counted_cash', 15, 2)->nullable();
            $table->json('notes_counted')->nullable();
            $table->string('close_note', 500)->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->dateTime('received_at')->nullable();
            $table->string('receive_note', 500)->nullable();
            $table->timestamps();
        });

        // One row for each way of paying, written when the till is closed.
        Schema::create('shop_till_money', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('till_id');
            $table->unsignedTinyInteger('method');
            $table->decimal('expected', 15, 2);
            $table->decimal('received', 15, 2)->nullable();
            $table->unsignedBigInteger('income_id')->nullable()->index();
            $table->unsignedBigInteger('payment_account_id')->nullable();
            $table->timestamps();
            $table->unique(['till_id', 'method']);
        });

        Schema::create('shop_sales', function (Blueprint $table) {
            $table->id();
            $table->string('number', 20)->unique();
            // The form's own number: a button pressed twice makes one sale.
            $table->string('once', 40)->unique();
            $table->unsignedBigInteger('till_id')->index();
            // student | staff | other
            $table->string('buyer_type', 10);
            $table->unsignedBigInteger('buyer_id')->nullable();
            $table->string('buyer_name', 150)->nullable();
            $table->decimal('total', 15, 2);
            $table->unsignedTinyInteger('method');
            $table->string('reference', 80)->nullable()->index();
            $table->decimal('given', 15, 2)->nullable();
            $table->unsignedBigInteger('sold_by')->index();
            $table->timestamps();
            $table->index(['buyer_type', 'buyer_id']);
            $table->index('created_at');
        });

        Schema::create('shop_sale_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sale_id')->index();
            $table->unsignedBigInteger('supply_item_id')->nullable()->index();
            // Or something lent that was lost or damaged, and is paid for.
            $table->unsignedBigInteger('loan_id')->nullable()->index();
            $table->string('name', 200);
            $table->unsignedInteger('quantity');
            $table->decimal('price', 15, 2);
            $table->unsignedInteger('returned')->default(0);
            $table->timestamps();
        });

        Schema::create('shop_returns', function (Blueprint $table) {
            $table->id();
            $table->string('once', 40)->index();
            $table->unsignedBigInteger('sale_id')->index();
            $table->unsignedBigInteger('sale_line_id');
            // The till the money was paid back from.
            $table->unsignedBigInteger('till_id')->index();
            $table->unsignedInteger('quantity');
            // Nothing when it was exchanged for another size.
            $table->decimal('amount', 15, 2)->default(0);
            $table->unsignedTinyInteger('method');
            $table->unsignedBigInteger('new_line_id')->nullable();
            $table->boolean('restocked')->default(true);
            $table->string('reason', 250);
            $table->unsignedBigInteger('done_by');
            $table->timestamps();
        });

        Schema::table('equipment_loans', function (Blueprint $table) {
            $table->decimal('charge_amount', 15, 2)->nullable();
            $table->unsignedBigInteger('charged_by')->nullable();
            $table->dateTime('charged_at')->nullable();
            $table->unsignedBigInteger('charge_sale_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('equipment_loans', fn (Blueprint $t) => $t->dropColumn(['charge_amount', 'charged_by', 'charged_at', 'charge_sale_id']));
        foreach (['shop_returns', 'shop_sale_lines', 'shop_sales', 'shop_till_money', 'shop_tills', 'shop_settings'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('supply_items', fn (Blueprint $t) => $t->dropColumn(['shop_product_id', 'size', 'size_order', 'sale_price', 'for_sale']));
        Schema::dropIfExists('shop_products');
    }
};
