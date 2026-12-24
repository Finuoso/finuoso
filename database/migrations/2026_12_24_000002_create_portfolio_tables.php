<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The portfolio tool — docs/portfolio-rules.md.
 *
 * An **account** holds **holdings** and some uninvested cash, and carries the
 * drift past which a holding is worth trading (its threshold). A holding's
 * target is a share of its account, so a sleeve's target is the sum of its
 * holdings' and is never stored twice. A target of zero is a holding being sold
 * out of (the sell list). The **target** row is the one stock/bond split the
 * user aims for across every account.
 *
 * Prices are typed, never fetched (ROADMAP: no holdings or price feeds), so a
 * holding keeps the date its price was read.
 *
 * No user is granted the tool here. It is new, and a new tool starts off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portfolio_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('group_name', 40)->nullable();
            $table->decimal('trade_threshold_pct', 5, 2)->default(2);
            $table->decimal('cash', 14, 2)->default(0);
            $table->text('note')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index('user_id');
        });

        Schema::create('portfolio_holdings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('portfolio_account_id')->constrained()->cascadeOnDelete();
            $table->string('sleeve', 40);
            $table->string('asset_class', 8);
            $table->string('symbol', 16)->nullable();
            $table->string('name', 80);
            $table->decimal('shares', 18, 6);
            $table->decimal('price', 14, 4);
            $table->decimal('cost_per_share', 14, 4)->nullable();
            $table->decimal('target_pct', 7, 4)->default(0);
            $table->date('price_on')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'portfolio_account_id']);
        });

        Schema::create('portfolio_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('stocks_pct', 5, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portfolio_targets');
        Schema::dropIfExists('portfolio_holdings');
        Schema::dropIfExists('portfolio_accounts');
    }
};
