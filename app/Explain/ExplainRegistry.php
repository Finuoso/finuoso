<?php

namespace App\Explain;

use App\Support\CurrentUser;
use Illuminate\Contracts\Container\Container;

/**
 * Every figure the app can show its working for. Adding one is a class in
 * Explainers/ and a line in TYPES — the bar App\Guidance\GuidanceRegistry and
 * App\Dashboard\WidgetRegistry already meet.
 *
 * Keys are dotted and named after the *figure*, not the page, because the same
 * explanation is reached from more than one place: the retirement health score
 * is on the Overview and on a dashboard widget, and both link to
 * `retirement.health` rather than each holding a copy.
 */
class ExplainRegistry
{
    /** @var array<string, class-string<Explainer>> */
    private const TYPES = [
        // Retirement. Ordered as the reader meets them on the Overview: the
        // verdict first, then the two figures it rests on, then what those two
        // are themselves built from (the compounding formula, the mix's own
        // return/volatility math), then the simulation that is only there
        // once they have pressed Run.
        'retirement.health' => Explainers\RetirementHealthExplainer::class,
        'retirement.required-pot' => Explainers\RequiredPotExplainer::class,
        'retirement.sustainable-spend' => Explainers\SustainableSpendExplainer::class,
        'retirement.projected-pot' => Explainers\ProjectedPotExplainer::class,
        'retirement.allocation' => Explainers\AllocationExplainer::class,
        'retirement.simulation' => Explainers\MonteCarloExplainer::class,
        // Debt.
        'debt.payoff-order' => Explainers\DebtPayoffOrderExplainer::class,
        // Insurance. One key rather than one per year: the year is an input.
        'insurance.needed' => Explainers\InsuranceNeedExplainer::class,
        // Health insurance: the care figure under each plan's total. Plan and
        // level are inputs, like the insurance year.
        'health.care-cost' => Explainers\HealthCareCostExplainer::class,
    ];

    /** @var array<string, Explainer> */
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

    public function get(string $key): Explainer
    {
        return $this->resolved[$key] ??= $this->container->make(self::TYPES[$key]);
    }

    /** @return array<string, Explainer> */
    public function all(): array
    {
        foreach ($this->keys() as $key) {
            $this->get($key);
        }

        return $this->resolved;
    }

    /**
     * The explainers this user may reach. keys()/get()/all() stay complete on
     * purpose, exactly as the guidance and widget registries do: a page rendered
     * before Accounts was turned off can still hold a link, and asking for it
     * must 404 rather than fatal on an unguarded lookup.
     *
     * Never remove a key from TYPES to hide an explainer — filter here instead.
     *
     * @return array<string, Explainer>
     */
    public function available(): array
    {
        $accounts = CurrentUser::accountsEnabled();

        // A module's surfaces follow that module (docs/module-rules.md), the
        // same filter-never-delete arrangement as the accounts one.
        return array_filter($this->all(), fn (Explainer $explainer) => ($accounts || ! $explainer->requiresAccounts())
            && ($explainer->module() === null || CurrentUser::moduleEnabled($explainer->module())));
    }
}
