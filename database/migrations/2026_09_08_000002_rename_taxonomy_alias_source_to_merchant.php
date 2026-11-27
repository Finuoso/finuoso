<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `category_aliases.source` = 'taxonomy' becomes 'merchant'.
 *
 * The word was wrong in a way worth fixing rather than living with: these are
 * the labels one bundled, synthetic merchant dataset answers in, not a taxonomy
 * anybody published, and the enum case and the settings card were renamed for
 * the same reason (see App\Enums\MerchantLabel). The column is display only, so
 * keeping the old backing value under a renamed case would have worked — and
 * left the database and the code disagreeing forever for no gain.
 *
 * Reversible, and safe to run twice: both directions are a scoped UPDATE on a
 * value nothing else reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('category_aliases')->where('source', 'taxonomy')->update(['source' => 'merchant']);
    }

    public function down(): void
    {
        DB::table('category_aliases')->where('source', 'merchant')->update(['source' => 'taxonomy']);
    }
};
