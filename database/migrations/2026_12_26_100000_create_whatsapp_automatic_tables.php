<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automatic WhatsApp messages: the school's connection to Meta, who agreed to
 * be written to, the lists an office checks before they go, and what became of
 * every message. Adds only; everything stays off until a school connects.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('whatsapp_accounts')) {
            Schema::create('whatsapp_accounts', function (Blueprint $table) {
                $table->id();
                $table->boolean('enabled')->default(false);
                $table->string('phone_number_id', 40)->nullable();
                $table->string('waba_id', 40)->nullable();
                $table->text('access_token')->nullable();    // encrypted
                $table->text('app_secret')->nullable();      // encrypted
                $table->string('verify_token', 64)->nullable();
                $table->string('display_number', 40)->nullable();
                $table->string('verified_name')->nullable();
                $table->string('quality', 20)->nullable();
                $table->string('limit_tier', 40)->nullable();
                $table->text('modes')->nullable();           // kind => off | check | auto
                $table->text('settings')->nullable();
                $table->text('templates')->nullable();       // kind => name, status, category, reason
                $table->string('problem_code', 20)->nullable();
                $table->string('problem', 500)->nullable();  // why sending stopped, until someone checks the connection again
                $table->timestamp('checked_at')->nullable();
                $table->timestamp('webhook_verified_at')->nullable();
                $table->timestamp('last_webhook_at')->nullable();
                $table->date('planned_on')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('whatsapp_consents')) {
            Schema::create('whatsapp_consents', function (Blueprint $table) {
                $table->id();
                $table->string('person_type', 20);           // student | applicant | application | staff
                $table->unsignedBigInteger('person_id');
                $table->boolean('agreed');
                $table->boolean('parent_agreed')->default(false); // the student also lets the school write to the parent about fees
                $table->string('how', 20);                   // portal | form | office | reply
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->timestamp('answered_at')->nullable();
                $table->timestamps();

                $table->unique(['person_type', 'person_id']);
            });
        }

        if (!Schema::hasTable('whatsapp_batches')) {
            Schema::create('whatsapp_batches', function (Blueprint $table) {
                $table->id();
                $table->string('kind', 40);
                $table->string('about', 191);                // what makes it one list: the day, the results
                $table->string('title');
                $table->string('status', 20)->default('check'); // check | sent | dropped
                $table->longText('left_out')->nullable();    // who is not on it, and why
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'kind']);
            });
        }

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            if (!Schema::hasColumn('whatsapp_messages', 'direction')) {
                $table->string('direction', 3)->default('out')->after('id');
                $table->unsignedBigInteger('user_id')->nullable()->index()->after('application_id'); // a member of staff
                $table->boolean('to_parent')->default(false)->after('user_id');
                $table->unsignedBigInteger('batch_id')->nullable()->index()->after('to_parent');
                $table->string('once', 191)->nullable()->unique()->after('batch_id'); // the same message is never queued twice
                $table->text('about')->nullable()->after('once');       // what it needs to be written again before sending
                $table->string('template', 100)->nullable()->after('body');
                $table->string('wamid', 191)->nullable()->index()->after('template'); // Meta's own number for it
                $table->unsignedTinyInteger('tries')->default(0)->after('status');
                $table->string('error_code', 20)->nullable()->after('tries');
                $table->string('error', 500)->nullable()->after('error_code');
                $table->timestamp('send_after')->nullable()->after('error');
                $table->timestamp('sent_at')->nullable()->after('send_after');
                $table->timestamp('delivered_at')->nullable()->after('sent_at');
                $table->timestamp('read_at')->nullable()->after('delivered_at');
                $table->timestamp('seen_at')->nullable()->after('read_at');  // a reply the office has read
                $table->index(['status', 'send_after']);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_accounts');
        Schema::dropIfExists('whatsapp_consents');
        Schema::dropIfExists('whatsapp_batches');
        if (Schema::hasColumn('whatsapp_messages', 'direction')) {
            Schema::table('whatsapp_messages', function (Blueprint $table) {
                $table->dropIndex(['status', 'send_after']);
                $table->dropColumn(['direction', 'user_id', 'to_parent', 'batch_id', 'once', 'about', 'template', 'wamid', 'tries', 'error_code', 'error', 'send_after', 'sent_at', 'delivered_at', 'read_at', 'seen_at']);
            });
        }
    }
};
