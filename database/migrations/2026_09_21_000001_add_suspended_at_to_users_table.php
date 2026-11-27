<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The operator's lever over an existing account.
 *
 * One nullable timestamp, and deliberately nothing beside it. No index: this
 * table holds tens of rows and the admin list is a full scan either way. And no
 * `suspended_reason` column — a reason shown to the suspended user is a support
 * conversation this app has no channel for, and a reason kept for the operator
 * belongs in storage/logs/auth.log, which is already the audit trail, already
 * outlives the account, and is already what fail2ban reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->after('is_admin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('suspended_at');
        });
    }
};
