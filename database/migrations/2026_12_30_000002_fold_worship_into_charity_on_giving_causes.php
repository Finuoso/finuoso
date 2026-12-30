<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Place of worship" was a kind of cause that worked exactly as "Charity or
 * nonprofit" does, for tax as for everything else, so the two are one kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('giving_causes')->where('kind', 'worship')->update(['kind' => 'charity']);
    }

    /** Which causes were which is not kept, and 'charity' is a kind every version reads. */
    public function down(): void {}
};
