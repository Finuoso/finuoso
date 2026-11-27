<?php

namespace App\DebtPlanning;

use Illuminate\Contracts\Container\Container;

/**
 * Every kind of move a payoff plan knows how to make. Adding one is a class in
 * Actions/ and a line in TYPES — the bar App\Dashboard\WidgetRegistry and
 * App\Guidance\GuidanceRegistry already meet.
 *
 * Never remove a key from TYPES to retire an action: a stored debt_plan_actions
 * row would then fatal on an unguarded lookup, which is the trap WidgetRegistry
 * documents. Filter in available() instead and leave the class in place.
 */
class ActionRegistry
{
    /** @var array<string, class-string<PlanAction>> */
    private const TYPES = [
        'balance_transfer' => Actions\BalanceTransfer::class,
        'lump_sum' => Actions\LumpSum::class,
        'rate_change' => Actions\RateChange::class,
        'new_debt' => Actions\NewDebt::class,
    ];

    /** @var array<string, PlanAction> */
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

    public function get(string $key): PlanAction
    {
        return $this->resolved[$key] ??= $this->container->make(self::TYPES[$key]);
    }

    /** @return array<string, PlanAction> */
    public function all(): array
    {
        foreach ($this->keys() as $key) {
            $this->get($key);
        }

        return $this->resolved;
    }

    /**
     * The actions a user may add today. Complete for now; it exists so that
     * retiring one never tempts anybody to delete a key from TYPES.
     *
     * @return array<string, PlanAction>
     */
    public function available(): array
    {
        return $this->all();
    }
}
