<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->unsignedSmallInteger('sort_order')->default(0)->after('show_as');
        });

        // Preserve the current alphabetical-within-group presentation so existing
        // users see no reshuffle the moment drag-to-reorder ships.
        DB::table('categories')
            ->select('id', 'user_id', 'cash_flow', 'group_name')
            ->orderBy('user_id')->orderBy('cash_flow')->orderBy('group_name')->orderBy('name')
            ->get()
            ->groupBy(fn ($row) => $row->user_id.'|'.$row->cash_flow.'|'.$row->group_name)
            ->each(function ($rows) {
                foreach ($rows->values() as $i => $row) {
                    DB::table('categories')->where('id', $row->id)->update(['sort_order' => $i]);
                }
            });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'cash_flow', 'group_name']);
            $table->index(['user_id', 'cash_flow', 'group_name', 'sort_order'], 'categories_user_cash_flow_group_sort_index');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropIndex('categories_user_cash_flow_group_sort_index');
            $table->index(['user_id', 'cash_flow', 'group_name']);
            $table->dropColumn('sort_order');
        });
    }
};
