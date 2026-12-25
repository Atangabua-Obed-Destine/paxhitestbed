<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What every role held after the last permissions:sync, so the next one can
 * tell a right somebody took away from a right nobody has been given yet.
 * One row. See App\Services\RightsTakenAway.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('permission_sync_memory')) {
            return;
        }
        Schema::create('permission_sync_memory', function (Blueprint $table) {
            $table->id();
            $table->longText('grants');     // ["role_id:permission_id", ...] as the last sync left them
            $table->longText('taken_away'); // the same, for rights removed since and to be left off
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permission_sync_memory');
    }
};
