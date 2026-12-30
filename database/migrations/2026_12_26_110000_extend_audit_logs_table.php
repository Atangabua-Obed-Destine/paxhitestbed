<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One thing a person did becomes one line (lead), and what it changed hangs
 * under it (action_id). The other columns are what the audit page searches and
 * filters by; `php artisan audit:prepare` fills them for the lines already
 * there. Nothing that was recorded is changed or removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('action_id')->nullable()->index();
            $table->boolean('lead')->default(true);
            $table->boolean('routine')->default(false);
            $table->boolean('prepared')->default(false)->index();
            $table->string('table_name', 64)->nullable();
            $table->string('who', 150)->nullable();
            $table->unsignedBigInteger('acting_admin_id')->nullable()->index();
            $table->string('source', 20)->nullable();
            $table->string('method', 8)->nullable();
            $table->string('route', 120)->nullable();
            $table->string('outcome', 20)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('about_type', 20)->nullable();
            $table->unsignedBigInteger('about_id')->nullable();
            $table->string('subject', 191)->nullable();
            $table->string('areas', 120)->nullable();
            $table->string('kinds', 120)->nullable();
            $table->string('flags', 160)->nullable();
            $table->unsignedInteger('changes')->nullable();

            $table->index(['lead', 'routine', 'created_at']);
            $table->index(['about_type', 'about_id']);
            $table->index(['table_name', 'auditable_id']);
        });

        // A long address, browser name or text used to be cut without a word.
        $table = DB::getTablePrefix() . 'audit_logs';
        DB::statement("ALTER TABLE `{$table}` MODIFY `old_values` MEDIUMTEXT NULL, MODIFY `new_values` MEDIUMTEXT NULL, MODIFY `url` TEXT NULL, MODIFY `user_agent` VARCHAR(500) NULL");

        Schema::create('audit_seals', function (Blueprint $table) {
            $table->id();
            $table->date('day')->unique();
            $table->unsignedInteger('line_count');
            $table->char('digest', 64);
            $table->char('chain', 64);
            $table->timestamp('checked_at')->nullable();
            $table->boolean('intact')->default(true);
            $table->unsignedInteger('found_count')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_seals');

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['lead', 'routine', 'created_at']);
            $table->dropIndex(['about_type', 'about_id']);
            $table->dropIndex(['table_name', 'auditable_id']);
            $table->dropIndex(['action_id']);
            $table->dropIndex(['prepared']);
            $table->dropIndex(['acting_admin_id']);
            $table->dropColumn([
                'action_id', 'lead', 'routine', 'prepared', 'table_name', 'who', 'acting_admin_id', 'source', 'method', 'route',
                'outcome', 'note', 'about_type', 'about_id', 'subject', 'areas', 'kinds', 'flags', 'changes',
            ]);
        });
    }
};
