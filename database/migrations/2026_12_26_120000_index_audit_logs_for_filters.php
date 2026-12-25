<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The audit list is counted, filtered and put in order from this index alone.
 * Without it every page read the whole log, with all its values, three times.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->index(['lead', 'routine', 'created_at', 'id', 'areas', 'kinds', 'flags'], 'audit_logs_list_index');
            $table->dropIndex(['lead', 'routine', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->index(['lead', 'routine', 'created_at']);
            $table->dropIndex('audit_logs_list_index');
        });
    }
};
