<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Max-device enforcement:
 *  - pending_logins: short-lived, single-use tokens issued when a
 *    credential/Google login is blocked by the device limit. Only the
 *    sha256 hash is stored; the plain token rides in the login
 *    response (email) or the URL fragment (Google), never in logs.
 *  - sessions.device_hash mirrors the session payload's
 *    auth_device_hash so distinct devices can be counted/grouped
 *    without unserializing payloads.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pending_logins')) {
            Schema::create('pending_logins', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->string('token_hash', 64)->unique();
                $t->string('method', 16)->default('password'); // password|google
                $t->string('ua_hash', 64);
                $t->string('ip_address', 45)->nullable();
                $t->timestamp('expires_at');
                $t->timestamp('used_at')->nullable();
                $t->timestamps();
                $t->index(['user_id', 'expires_at']);
            });
        }
        if (Schema::hasTable('sessions') && ! Schema::hasColumn('sessions', 'device_hash')) {
            Schema::table('sessions', fn (Blueprint $t) => $t->string('device_hash', 64)->nullable()->index());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_logins');
        if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'device_hash')) {
            Schema::table('sessions', fn (Blueprint $t) => $t->dropColumn('device_hash'));
        }
    }
};
