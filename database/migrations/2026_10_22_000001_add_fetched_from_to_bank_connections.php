<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The oldest day any successful request on a connection has covered: what
     * an "Import from" date may reach without asking the provider again.
     * A connection synced before this column is backfilled from its oldest
     * row received — later than the truth when the first days were quiet, but
     * never earlier, so it can only under-offer.
     */
    public function up(): void
    {
        Schema::table('bank_connections', function (Blueprint $table) {
            $table->date('fetched_from')->nullable()->after('last_synced_at');
        });

        $oldest = DB::table('remote_transactions')
            ->join('remote_accounts', 'remote_accounts.id', '=', 'remote_transactions.remote_account_id')
            ->whereNotNull('remote_transactions.posted_on')
            ->groupBy('remote_accounts.bank_connection_id')
            ->selectRaw('remote_accounts.bank_connection_id as connection_id, min(remote_transactions.posted_on) as oldest')
            ->pluck('oldest', 'connection_id');

        foreach ($oldest as $connectionId => $date) {
            DB::table('bank_connections')->where('id', $connectionId)->update(['fetched_from' => substr((string) $date, 0, 10)]);
        }
    }

    public function down(): void
    {
        Schema::table('bank_connections', function (Blueprint $table) {
            $table->dropColumn('fetched_from');
        });
    }
};
