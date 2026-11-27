<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Dev and test only (docker/php/entrypoint.sh runs migrate --seed outside
        // production). A deployed install never seeds: its administrator is created
        // at /setup (App\Support\FirstRunSetup). The password is random and
        // unusable: set a real one with
        // `php artisan finuoso:set-password owner@finuoso.local` before logging in.
        User::query()->firstOrCreate(
            ['email' => 'owner@finuoso.local'],
            ['name' => 'Owner', 'password' => bcrypt(str()->random(32))],
        )->forceFill(['is_admin' => true])->save();
    }
}
