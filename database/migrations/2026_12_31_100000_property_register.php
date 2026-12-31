<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The lending desks' list becomes the register of everything the school owns:
 * each item gets a room, a person who answers for it, what it cost, and its
 * moves and repairs. Everything already listed stays lendable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_places', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            // lab | classroom | office | library | store | hostel | other
            $table->string('kind', 20)->default('other')->index();
            $table->unsignedBigInteger('class_room_id')->nullable()->index();
            $table->unsignedBigInteger('keeper_id')->nullable()->index();
            $table->string('notes', 500)->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::table('equipment_items', function (Blueprint $table) {
            $table->unsignedBigInteger('place_id')->nullable()->index()->after('category');
            $table->unsignedBigInteger('keeper_id')->nullable()->index()->after('place_id');
            $table->boolean('lendable')->default(true)->after('keeper_id');
            $table->string('brand', 120)->nullable()->after('lendable');
            $table->string('serial_number', 120)->nullable()->index()->after('brand');
            // good | worn | poor
            $table->string('condition', 10)->nullable()->after('serial_number');
            $table->date('bought_on')->nullable()->after('condition');
            $table->decimal('cost', 15, 2)->nullable()->after('bought_on');
            $table->string('supplier', 150)->nullable()->after('cost');
            $table->date('warranty_until')->nullable()->after('supplier');
        });

        Schema::create('equipment_moves', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('equipment_item_id')->index();
            $table->unsignedBigInteger('from_place_id')->nullable();
            $table->unsignedBigInteger('to_place_id')->nullable();
            $table->unsignedBigInteger('from_keeper_id')->nullable();
            $table->unsignedBigInteger('to_keeper_id')->nullable();
            $table->string('reason', 250)->nullable();
            $table->unsignedBigInteger('moved_by')->nullable();
            $table->timestamps();
        });

        Schema::create('equipment_repairs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('equipment_item_id')->index();
            $table->string('problem', 500);
            $table->string('sent_to', 150)->nullable();
            $table->date('sent_on');
            $table->date('expected_on')->nullable();
            $table->unsignedBigInteger('opened_by')->nullable();
            $table->date('finished_on')->nullable()->index();
            // fixed | beyond_repair
            $table->string('outcome', 20)->nullable();
            $table->decimal('cost', 15, 2)->nullable();
            $table->string('result_note', 500)->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_repairs');
        Schema::dropIfExists('equipment_moves');
        Schema::table('equipment_items', function (Blueprint $table) {
            $table->dropColumn(['place_id', 'keeper_id', 'lendable', 'brand', 'serial_number', 'condition', 'bought_on', 'cost', 'supplier', 'warranty_until']);
        });
        Schema::dropIfExists('equipment_places');
    }
};
