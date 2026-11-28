<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\ModuleRegistry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Every factory user has every optional tool turned on — the state the
     * create_user_modules migration leaves an existing account in — so a test of
     * the insurance pages need not say so. A real sign-up (invite, first-run setup,
     * Google) starts with none; a test of that path, or of a tool being off, uses
     * coreOnly(). See docs/module-rules.md.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (User $user) {
            foreach (app(ModuleRegistry::class)->keys() as $key) {
                $user->modules()->forceCreate(['user_id' => $user->id, 'module' => $key, 'enabled_at' => now()]);
            }
        });
    }

    /**
     * No optional tools — what a brand-new account starts with. A callback rather
     * than a flag, because a factory rebuilds itself on every state() and only its
     * callbacks survive; this one runs after configure()'s and undoes it.
     */
    public function coreOnly(): static
    {
        return $this->afterCreating(function (User $user) {
            $user->modules()->delete();
            $user->unsetRelation('modules');
        });
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
