<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('group_name', 40);
            $table->unsignedTinyInteger('cash_flow');
            $table->unsignedTinyInteger('show_as');
            $table->timestamps();

            $table->unique(['user_id', 'name']);
            $table->index(['user_id', 'cash_flow', 'group_name']);
        });

        Schema::create('budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->decimal('amount', 12)->default(0);
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['category_id', 'year']);
            $table->index(['user_id', 'year']);
        });

        Schema::create('budget_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->decimal('amount', 12);
            $table->string('note')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('tracking_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->decimal('amount', 12);
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['category_id', 'year', 'month']);
            $table->index(['user_id', 'year']);
        });

        Schema::create('retirement_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->date('birth_date');
            $table->unsignedTinyInteger('target_retirement_age');
            $table->decimal('target_amount', 14);
            $table->timestamps();
        });

        Schema::create('retirement_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->decimal('balance', 14);
            $table->decimal('monthly_contribution', 12)->default(0);
            $table->decimal('employer_match_monthly', 12)->default(0);
            $table->decimal('expected_return_pct', 5)->default(0);
            $table->timestamps();
        });

        Schema::create('savings_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->decimal('target_amount', 12);
            $table->date('target_date');
            $table->decimal('current_amount', 12)->default(0);
            $table->date('started_on');
            $table->timestamps();
        });

        Schema::create('debt_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->decimal('balance', 12);
            $table->decimal('apr_pct', 5);
            $table->decimal('minimum_payment', 10);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('debt_accounts');
        Schema::dropIfExists('savings_goals');
        Schema::dropIfExists('retirement_accounts');
        Schema::dropIfExists('retirement_plans');
        Schema::dropIfExists('tracking_entries');
        Schema::dropIfExists('budget_items');
        Schema::dropIfExists('budgets');
        Schema::dropIfExists('categories');
    }
};
