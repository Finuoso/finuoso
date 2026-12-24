<?php

namespace App\Modules;

use App\Models\User;
use Illuminate\Contracts\Container\Container;

/**
 * Every optional tool, and the two layers that decide whether one is on.
 *
 * The operator decides what the instance **offers** (`FINUOSO_MODULES`, default
 * every module); each user **enables** what they want from that set, one
 * `user_modules` row per tool. A module that is not offered is off for everyone,
 * whatever their rows say, and its rows and data are left exactly as they are, so
 * offering it again brings each user back to where they were.
 *
 * Keys are append-only, the WidgetRegistry rule: a stored `user_modules` row must
 * always resolve.
 */
class ModuleRegistry
{
    /** @var array<string, class-string<Module>> */
    private const TYPES = [
        LifeInsuranceModule::KEY => LifeInsuranceModule::class,
        HealthInsuranceModule::KEY => HealthInsuranceModule::class,
        GivingModule::KEY => GivingModule::class,
        InvestmentPerformanceModule::KEY => InvestmentPerformanceModule::class,
    ];

    /** @var array<string, Module> */
    private array $resolved = [];

    public function __construct(private Container $container) {}

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(self::TYPES);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, self::TYPES);
    }

    public function get(string $key): Module
    {
        return $this->resolved[$key] ??= $this->container->make(self::TYPES[$key]);
    }

    /** @return array<string, Module> */
    public function all(): array
    {
        foreach ($this->keys() as $key) {
            $this->get($key);
        }

        return $this->resolved;
    }

    /**
     * What this instance offers. An unset or blank `finuoso.modules.offered` means
     * every module; an unknown name in the list is ignored rather than fatal, so a
     * typo in `.env` hides nothing it did not mean to.
     *
     * @return array<string, Module>
     */
    public function offered(): array
    {
        $offered = config('finuoso.modules.offered');

        if ($offered === null) {
            return $this->all();
        }

        return array_intersect_key($this->all(), array_flip($offered));
    }

    public function isOffered(string $key): bool
    {
        return array_key_exists($key, $this->offered());
    }

    /** @return array<string, Module> the offered modules this user has turned on */
    public function enabledFor(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        return array_intersect_key($this->offered(), array_flip($user->enabledModuleKeys()));
    }

    public function isEnabled(string $key, ?User $user): bool
    {
        return array_key_exists($key, $this->enabledFor($user));
    }
}
