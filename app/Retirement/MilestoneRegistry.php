<?php

namespace App\Retirement;

use Illuminate\Contracts\Container\Container;

/**
 * Every kind of change a retirement plan knows how to make to itself. Adding
 * one is a class in Milestones/ and a line in TYPES — the bar
 * App\Dashboard\WidgetRegistry, App\Guidance\GuidanceRegistry,
 * App\Support\ViewPreference and App\DebtPlanning\ActionRegistry already meet.
 *
 * Never remove a key from TYPES to retire a milestone: a stored
 * retirement_milestones row would then fatal on an unguarded lookup, which is
 * the trap WidgetRegistry documents. Filter in available() instead and leave
 * the class in place.
 */
class MilestoneRegistry
{
    /** @var array<string, class-string<Milestone>> */
    private const TYPES = [
        'allocation_shift' => Milestones\AllocationShift::class,
        'return_change' => Milestones\ReturnChange::class,
        'one_off' => Milestones\OneOff::class,
        'income_stream' => Milestones\IncomeStream::class,
        'spend_change' => Milestones\SpendChange::class,
        'contribution_change' => Milestones\ContributionChange::class,
    ];

    /** @var array<string, Milestone> */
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

    public function get(string $key): Milestone
    {
        return $this->resolved[$key] ??= $this->container->make(self::TYPES[$key]);
    }

    /** @return array<string, Milestone> */
    public function all(): array
    {
        foreach ($this->keys() as $key) {
            $this->get($key);
        }

        return $this->resolved;
    }

    /**
     * The milestones a user may add today. Complete for now; it exists so that
     * retiring one never tempts anybody to delete a key from TYPES.
     *
     * @return array<string, Milestone>
     */
    public function available(): array
    {
        return $this->all();
    }
}
