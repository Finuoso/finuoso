<?php

namespace App\Dashboard;

use App\Support\CurrentUser;
use Illuminate\Contracts\Container\Container;

class WidgetRegistry
{
    /** @var array<string, class-string<WidgetType>> */
    private const TYPES = [
        'next-steps' => Widgets\NextStepsWidget::class,
        'budget-tracking' => Widgets\BudgetTrackingWidget::class,
        'upcoming-bills' => Widgets\UpcomingBillsWidget::class,
        'savings-goals' => Widgets\SavingsGoalsWidget::class,
        'retirement-health' => Widgets\RetirementHealthWidget::class,
        'life-insurance' => Widgets\LifeInsuranceWidget::class,
        'debt-payoff' => Widgets\DebtPayoffWidget::class,
        'net-worth' => Widgets\NetWorthWidget::class,
        'monthly-cash-flow' => Widgets\MonthlyCashFlowWidget::class,
        'account-spotlight' => Widgets\AccountSpotlightWidget::class,
        'savings-goal-spotlight' => Widgets\SavingsGoalSpotlightWidget::class,
        'category-spotlight' => Widgets\CategorySpotlightWidget::class,
    ];

    /**
     * Seeded for a user with no saved layout.
     *
     * Next Steps leads, because the account this list is laid out for is by
     * definition one with nothing in it yet, and on that dashboard every other
     * card is an empty state. Only ever seeded — an existing user's layout is
     * untouched, and they add it from the widget picker like any other.
     */
    public const DEFAULTS = ['next-steps', 'budget-tracking', 'savings-goals', 'retirement-health', 'life-insurance'];

    /** @var array<string, WidgetType> */
    private array $resolved = [];

    public function __construct(private Container $container) {}

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(self::TYPES);
    }

    public function get(string $key): WidgetType
    {
        return $this->resolved[$key] ??= $this->container->make(self::TYPES[$key]);
    }

    /** @return array<string, WidgetType> */
    public function all(): array
    {
        foreach ($this->keys() as $key) {
            $this->get($key);
        }

        return $this->resolved;
    }

    /**
     * The types this user may add and see. keys()/get()/all() stay complete on
     * purpose: a user who turns Accounts off may still own saved rows of an
     * account-only type, and those have to keep resolving so they can come back
     * untouched when the feature is turned on again.
     *
     * @return array<string, WidgetType>
     */
    public function available(): array
    {
        $accounts = CurrentUser::accountsEnabled();

        // A module's surfaces follow that module (docs/module-rules.md), the
        // same filter-never-delete arrangement as the accounts one.
        return array_filter($this->all(), fn (WidgetType $type) => ($accounts || ! $type->requiresAccounts())
            && ($type->module() === null || CurrentUser::moduleEnabled($type->module())));
    }
}
