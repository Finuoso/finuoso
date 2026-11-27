<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The email that says a bank feed has stopped (the attention-mail rule in
 * docs/bank-sync-rules.md). `failing_since` is when the current run of
 * trouble began — `last_error_at` moves on every failure, so it cannot say —
 * and `attention_mailed_at` is what makes the mail once per run of trouble
 * rather than once per failed sync. `bank_emails` is its opt-out, a column
 * beside `release_emails` for the reason that one is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_connections', function (Blueprint $table) {
            $table->timestamp('failing_since')->nullable()->after('last_error_at');
            $table->timestamp('attention_mailed_at')->nullable()->after('failing_since');
        });
        Schema::table('user_settings', function (Blueprint $table) {
            $table->boolean('bank_emails')->default(true)->after('release_emails');
        });
    }

    public function down(): void
    {
        Schema::table('bank_connections', function (Blueprint $table) {
            $table->dropColumn(['failing_since', 'attention_mailed_at']);
        });
        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn('bank_emails');
        });
    }
};
