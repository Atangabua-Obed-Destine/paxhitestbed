<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data migration, phase 3: switching migrated students' logins on.
 *
 * Imported students arrive with no login. At go-live the school activates
 * them a group at a time: each gets a temporary password on a printed slip
 * and must choose their own at first sign-in. migration_activations is the
 * log of who switched which group on, and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            if (!Schema::hasColumn('students', 'must_change_password')) {
                $table->boolean('must_change_password')->default(false)->after('password_text');
            }
            if (!Schema::hasColumn('students', 'activation_id')) {
                $table->unsignedBigInteger('activation_id')->nullable()->index()->after('migration_batch_id');
            }
            if (!Schema::hasColumn('students', 'activated_at')) {
                $table->timestamp('activated_at')->nullable()->after('activation_id');
            }
        });

        if (!Schema::hasTable('migration_activations')) {
            Schema::create('migration_activations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('migration_batch_id')->index();
                $table->json('filters')->nullable();
                $table->unsignedInteger('students')->default(0);
                $table->unsignedInteger('emailed')->default(0);
                $table->json('history')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_activations');
        Schema::table('students', function (Blueprint $table) {
            foreach (['must_change_password', 'activation_id', 'activated_at'] as $col) {
                if (Schema::hasColumn('students', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
