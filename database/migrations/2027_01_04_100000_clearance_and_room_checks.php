<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clearance of people who leave, and checking a room against its list.
 * What a person still has is never stored: it is read from the loans, the
 * library, the shop and so on each time. Only the decision is kept here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clearances', function (Blueprint $table) {
            $table->id();
            // student | staff
            $table->string('person_type', 10);
            $table->unsignedBigInteger('person_id');
            $table->string('reason', 20);
            $table->string('note', 250)->nullable();
            // What was still open when a manager cleared the person all the same, and why.
            $table->json('left_open')->nullable();
            $table->string('allowed_because', 250)->nullable();
            $table->unsignedBigInteger('given_by');
            $table->dateTime('undone_at')->nullable();
            $table->unsignedBigInteger('undone_by')->nullable();
            $table->string('undo_reason', 250)->nullable();
            $table->timestamps();
            $table->index(['person_type', 'person_id']);
        });

        Schema::create('equipment_checks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('place_id')->index();
            // counting | waiting | approved | refused
            $table->string('state', 10)->default('counting')->index();
            $table->string('note', 250)->nullable();
            $table->unsignedBigInteger('counted_by');
            $table->dateTime('sent_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->string('decision_note', 250)->nullable();
            $table->timestamps();
        });

        Schema::create('equipment_check_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('equipment_check_id');
            $table->unsignedBigInteger('equipment_item_id')->index();
            // False for something that was seen here but is listed elsewhere.
            $table->boolean('listed')->default(true);
            $table->dateTime('seen_at')->nullable();
            $table->unsignedBigInteger('seen_by')->nullable();
            $table->string('condition', 10)->nullable();
            // Filled when the check is handed in: seen | away | missing | extra; the words say where it is.
            $table->string('result', 10)->nullable();
            $table->string('where_now', 190)->nullable();
            // Filled when it is approved: lost | looking | moved | left
            $table->string('action', 10)->nullable();
            $table->timestamps();
            $table->unique(['equipment_check_id', 'equipment_item_id'], 'check_line_once');
        });

        // The day an item was said to be lost: the loan changes again when it is charged and paid.
        Schema::table('equipment_loans', fn (Blueprint $table) => $table->dateTime('lost_at')->nullable()->index());
        DB::table('equipment_loans')->where('status', 'lost')->update(['lost_at' => DB::raw('coalesce(charged_at, updated_at)')]);
    }

    public function down(): void
    {
        Schema::table('equipment_loans', fn (Blueprint $table) => $table->dropColumn('lost_at'));
        Schema::dropIfExists('equipment_check_lines');
        Schema::dropIfExists('equipment_checks');
        Schema::dropIfExists('clearances');
    }
};
