<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supplies: things that are used up (paper, chalk, gloves, reagents), counted
 * by quantity in each room of `equipment_places`.
 *
 * `supply_stocks` is what is there now; `supply_movements` is every change that
 * led to it, never edited. Requests, deliveries and counts each write there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supply_items', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            $table->string('kind', 80)->nullable()->index();
            $table->string('unit', 40)->default('piece');
            // Below this, in all rooms together, it is time to buy.
            $table->decimal('least', 12, 2)->nullable();
            $table->boolean('expires')->default(false);
            // Where its purchases are filed on a supplier's bill.
            $table->unsignedBigInteger('expense_category_id')->nullable();
            $table->decimal('last_cost', 15, 2)->nullable();
            $table->string('notes', 500)->nullable();
            $table->boolean('status')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('supply_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supply_item_id');
            $table->unsignedBigInteger('place_id')->index();
            // The expiry date, or "none": a null would let the same row exist twice.
            $table->string('lot', 10)->default('none');
            $table->decimal('quantity', 12, 2)->default(0);
            $table->timestamps();
            $table->unique(['supply_item_id', 'place_id', 'lot']);
        });

        Schema::create('supply_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supply_item_id')->index();
            $table->unsignedBigInteger('place_id')->index();
            $table->string('lot', 10)->default('none');
            // opening | delivery | delivery_undone | issue | issue_back | move_out | move_in | count | written_off
            $table->string('kind', 20)->index();
            $table->decimal('change', 12, 2);
            // What was left in that room after it.
            $table->decimal('remaining', 12, 2);
            // One action writes one slip number on all its lines.
            $table->string('slip', 40)->index();
            // department | staff | student
            $table->string('to_type', 12)->nullable();
            $table->unsignedBigInteger('to_id')->nullable();
            $table->string('collected_by', 150)->nullable();
            // The request, delivery or count, or the issue being brought back.
            $table->unsignedBigInteger('source_id')->nullable()->index();
            $table->string('reason', 250)->nullable();
            $table->unsignedBigInteger('done_by')->nullable();
            $table->timestamps();
            $table->index(['to_type', 'to_id']);
        });

        Schema::create('supply_requests', function (Blueprint $table) {
            $table->id();
            $table->string('once', 40)->unique();
            $table->unsignedBigInteger('asked_by')->index();
            $table->unsignedBigInteger('department_id')->nullable()->index();
            $table->string('purpose', 250);
            $table->date('needed_on')->nullable();
            // waiting | approved | refused | given | closed | cancelled
            $table->string('state', 12)->default('waiting')->index();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 250)->nullable();
            $table->timestamps();
        });

        Schema::create('supply_request_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supply_request_id')->index();
            $table->unsignedBigInteger('supply_item_id')->index();
            $table->decimal('asked', 12, 2);
            $table->decimal('approved', 12, 2)->nullable();
            $table->decimal('given', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('supply_deliveries', function (Blueprint $table) {
            $table->id();
            $table->string('once', 40)->unique();
            $table->unsignedBigInteger('supplier_id')->nullable()->index();
            $table->unsignedBigInteger('place_id')->index();
            $table->date('received_on');
            $table->string('reference', 100)->nullable();
            $table->string('notes', 250)->nullable();
            $table->unsignedBigInteger('supplier_bill_id')->nullable()->index();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->unsignedBigInteger('undone_by')->nullable();
            $table->timestamps();
        });

        Schema::create('supply_delivery_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supply_delivery_id')->index();
            $table->unsignedBigInteger('supply_item_id')->index();
            $table->string('lot', 10)->default('none');
            $table->decimal('quantity', 12, 2);
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('supply_counts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('place_id')->index();
            // counting | waiting | approved | refused
            $table->string('state', 12)->default('counting')->index();
            $table->unsignedBigInteger('counted_by')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('note', 250)->nullable();
            $table->string('decision_note', 250)->nullable();
            $table->timestamps();
        });

        Schema::create('supply_count_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supply_count_id')->index();
            $table->unsignedBigInteger('supply_item_id');
            $table->string('lot', 10)->default('none');
            // What the system had at the moment the count was handed in.
            $table->decimal('expected', 12, 2)->nullable();
            $table->decimal('counted', 12, 2)->nullable();
            $table->string('reason', 250)->nullable();
            $table->timestamps();
            $table->unique(['supply_count_id', 'supply_item_id', 'lot']);
        });
    }

    public function down(): void
    {
        foreach (['supply_count_lines', 'supply_counts', 'supply_delivery_lines', 'supply_deliveries', 'supply_request_lines', 'supply_requests', 'supply_movements', 'supply_stocks', 'supply_items'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
