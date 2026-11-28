<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The optional tools each user has turned on — docs/module-rules.md.
 *
 * Every account that exists today is given both insurance tools, so upgrading
 * changes nothing for anybody already signed up. Only accounts created after this
 * start with the core alone. The keys are written out rather than read from
 * ModuleRegistry, because a migration has to mean the same thing forever.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('module', 64);
            $table->timestamp('enabled_at');
            $table->timestamps();

            $table->unique(['user_id', 'module']);
        });

        $now = now();

        DB::table('users')->orderBy('id')->select('id')->chunk(500, function ($users) use ($now) {
            $rows = [];

            foreach ($users as $user) {
                foreach (['life-insurance', 'health-insurance'] as $module) {
                    $rows[] = [
                        'user_id' => $user->id,
                        'module' => $module,
                        'enabled_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            DB::table('user_modules')->insert($rows);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_modules');
    }
};
