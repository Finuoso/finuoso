<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_savings_goal', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('savings_goal_id')->constrained()->cascadeOnDelete();
            $table->unique(['account_id', 'savings_goal_id']);
        });

        DB::table('savings_goals')->whereNotNull('account_id')
            ->select('id', 'account_id')->orderBy('id')
            ->each(function ($goal) {
                DB::table('account_savings_goal')->insert([
                    'account_id' => $goal->account_id,
                    'savings_goal_id' => $goal->id,
                ]);
            });

        Schema::table('savings_goals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_id');
        });
    }

    public function down(): void
    {
        Schema::table('savings_goals', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->after('user_id')
                ->constrained()->nullOnDelete();
        });

        DB::table('account_savings_goal')->orderBy('id')->each(function ($link) {
            DB::table('savings_goals')->where('id', $link->savings_goal_id)
                ->whereNull('account_id')->update(['account_id' => $link->account_id]);
        });

        Schema::dropIfExists('account_savings_goal');
    }
};
