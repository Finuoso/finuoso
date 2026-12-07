<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Disconnect every connection made through Teller, whose adapter is gone.
 *
 * Teller shut down, and its adapter left the tree with it. A connection row
 * still naming it would make the Bank connections card and a sync ask the
 * registry for an adapter that no longer exists. None should exist — Teller
 * stopped answering before 0.3.0 shipped, so nothing could connect through it
 * — but a self-hosted install that tried it in its sandbox may hold one.
 *
 * This is BankConnector::disconnect() minus the provider revoke, which is
 * impossible now: unwritten rows deleted, links released, credential wiped,
 * status Disconnected. A disconnected row is never drawn or synced, so no path
 * asks for the adapter again, and the written rows stay as the record of what
 * the connection brought in.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('bank_connections')->where('provider', 'teller')->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        $remotes = DB::table('remote_accounts')->whereIn('bank_connection_id', $ids)->pluck('id');
        // Only the written rows stay, as disconnect() keeps them.
        DB::table('remote_transactions')->whereIn('remote_account_id', $remotes)->where('state', '!=', 'written')->delete();
        DB::table('remote_accounts')->whereIn('id', $remotes)->update(['account_id' => null]);

        DB::table('bank_connections')->whereIn('id', $ids)->update([
            // The column is an encrypted:array cast and NOT NULL; this is what
            // the cast writes for [].
            'credentials' => Crypt::encryptString('[]'),
            'status' => 'disconnected',
        ]);
    }

    public function down(): void
    {
        // Nothing to restore: the credential is gone, and a disconnected
        // connection is never reconnected.
    }
};
