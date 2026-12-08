<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The chat assistant gives way to the activity bubble (App\Services\Activity).
 *
 * - activity_settings: "Ask" on or off per portal and a daily limit per person.
 *   It starts as the chat assistant was set: on where the chat was on.
 * - ask_questions: one row per question, only to count them against the daily
 *   limit. What was asked is not kept.
 * - The bubble's settings permissions go to the roles that had the chat's.
 * - The chat's tables and permissions are removed. Their data is not brought
 *   back by down(): restore the backup taken before this ran.
 */
return new class extends Migration
{
    protected array $chatPermissions = [
        'chat-setting-view', 'chat-setting-edit', 'chat-conversation-view', 'chat-conversation-delete',
        'chat-knowledge-view', 'chat-knowledge-create', 'chat-knowledge-edit', 'chat-knowledge-delete',
    ];

    public function up(): void
    {
        $old = Schema::hasTable('chat_settings') ? DB::table('chat_settings')->first() : null;
        $was = fn (string $surface) => $old && $old->is_enabled && $old->{'enabled_' . $surface};

        if (!Schema::hasTable('activity_settings')) {
            Schema::create('activity_settings', function (Blueprint $table) {
                $table->id();
                $table->boolean('ask_staff')->default(false);
                $table->boolean('ask_student')->default(false);
                $table->boolean('ask_applicant')->default(false);
                $table->unsignedSmallInteger('limit_staff')->default(30)->comment('Questions per person per day');
                $table->unsignedSmallInteger('limit_student')->default(15);
                $table->unsignedSmallInteger('limit_applicant')->default(10);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
            DB::table('activity_settings')->insert([
                'ask_staff' => $was('admin'), 'ask_student' => $was('student'), 'ask_applicant' => $was('application'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        if (!Schema::hasTable('ask_questions')) {
            Schema::create('ask_questions', function (Blueprint $table) {
                $table->id();
                $table->string('portal', 12);
                $table->unsignedBigInteger('person_id');
                $table->boolean('answered')->default(false);
                $table->timestamp('created_at')->nullable();
                $table->index(['portal', 'person_id', 'created_at']);
            });
        }

        // The bubble's settings: for the roles that could see and change the chat's.
        foreach (['activity-setting-view' => 'chat-setting-view', 'activity-setting-edit' => 'chat-setting-edit'] as $name => $from) {
            $permission = Permission::firstOrCreate(
                ['name' => $name, 'guard_name' => 'web'],
                ['group' => 'Activity bubble', 'title' => $name === 'activity-setting-view' ? 'View Settings' : 'Edit Settings']
            );
            $roles = Role::whereHas('permissions', fn ($q) => $q->where('name', $from))->get();
            if ($super = Role::where('name', 'Super Admin')->first()) {
                $roles->push($super);
            }
            foreach ($roles->unique('id') as $role) {
                if (!$role->hasPermissionTo($permission)) {
                    $role->givePermissionTo($permission);
                }
            }
        }

        Permission::whereIn('name', $this->chatPermissions)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_conversations');
        Schema::dropIfExists('chat_knowledge_entries');
        Schema::dropIfExists('chat_settings');
    }

    public function down(): void
    {
        Schema::dropIfExists('ask_questions');
        Schema::dropIfExists('activity_settings');
        Permission::whereIn('name', ['activity-setting-view', 'activity-setting-edit'])->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
