<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('release_announcements', function (Blueprint $table) {
            $table->id();
            // The idempotency key for the whole feature. finuoso:announce-release runs
            // on every healthy deploy, so redeploying a tag, rolling back to an older
            // one, or re-running deploy.sh after a partial failure must all be inert —
            // and each of those is just "this version already has a row".
            $table->string('version', 32)->unique();
            $table->unsignedSmallInteger('notes_count');
            $table->unsignedInteger('recipients');
            // Null means "recorded as already shipped, never emailed" — the backfill
            // below, and nothing else.
            $table->timestamp('announced_at')->nullable();
            $table->timestamps();
        });

        // Every version in the changelog *except the one being deployed* already
        // reached users before this feature existed; it is not news, and mailing a
        // four-release backlog on the first upgrade would be the worst possible
        // introduction. The current version is deliberately left out, so the release
        // carrying this feature is the first one announced.
        $current = config('finuoso.about.version');
        $now = now();

        $rows = collect(config('finuoso.about.changelog', []))
            ->reject(fn (array $release) => $release['version'] === $current)
            ->map(fn (array $release) => [
                'version' => $release['version'],
                'notes_count' => count($release['notes'] ?? []),
                'recipients' => 0,
                'announced_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->all();

        if ($rows !== []) {
            DB::table('release_announcements')->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('release_announcements');
    }
};
