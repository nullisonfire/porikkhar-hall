<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Session-hijack binding metadata on the database sessions table.
 *
 * Laravel's DatabaseSessionHandler rewrites ip_address/user_agent on
 * every request, so the login-time binding needs its own columns:
 * ua_hash (sha256 of the bound user-agent), bound_ip (IP at login),
 * device_label (human label for the security page). The authoritative
 * copy also lives in the session payload (auth_ua_hash /
 * auth_bound_ip / auth_device_label); these columns mirror it for
 * admin/student session lists and forensics. All nullable: legacy
 * sessions bind on first sight.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sessions')) {
            return;
        }
        $add = function (string $column, callable $define): void {
            if (! Schema::hasColumn('sessions', $column)) {
                Schema::table('sessions', $define);
            }
        };
        $add('ua_hash', fn (Blueprint $t) => $t->string('ua_hash', 64)->nullable());
        $add('bound_ip', fn (Blueprint $t) => $t->string('bound_ip', 45)->nullable());
        $add('device_label', fn (Blueprint $t) => $t->string('device_label', 120)->nullable());
    }

    public function down(): void
    {
        if (! Schema::hasTable('sessions')) {
            return;
        }
        foreach (['ua_hash', 'bound_ip', 'device_label'] as $column) {
            if (Schema::hasColumn('sessions', $column)) {
                Schema::table('sessions', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
