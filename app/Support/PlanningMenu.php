<?php

namespace App\Support;

use App\Models\User;
use App\Modules\ModuleRegistry;

/**
 * The Financial Planning menu: the three planning tools everyone has, and each
 * optional tool this reader has turned on, in the order they put them in
 * (Settings → Tools). The navbar and that page both read it, so the list the
 * reader drags is the menu they get. The menu order rule in docs/module-rules.md.
 */
final class PlanningMenu
{
    public function __construct(private ModuleRegistry $modules) {}

    /**
     * The entries in the reader's order, keyed by entry key.
     *
     * A key the stored order names but the menu no longer has (a tool turned off)
     * is passed over, not removed, so turning it on again finds its place. One the
     * order never named (a tool turned on since) goes where the default order has
     * it: after the nearest entry that comes before it there.
     *
     * @return array<string, array{key: string, label: string, route: string, active: list<string>}>
     */
    public function for(?User $user): array
    {
        $entries = $this->entries($user);
        $defaults = array_keys($entries);
        // A restored export can carry anything here, so only strings are read.
        $stored = array_filter((array) ($user?->settings->tool_order ?? []), is_string(...));
        $order = array_values(array_intersect(array_unique($stored), $defaults));

        foreach ($defaults as $i => $key) {
            if (in_array($key, $order, true)) {
                continue;
            }

            // Every default before this one is placed by now, so its neighbour is.
            $at = $i === 0 ? 0 : array_search($defaults[$i - 1], $order, true) + 1;
            array_splice($order, $at, 0, [$key]);
        }

        return array_replace(array_flip($order), $entries);
    }

    /**
     * Every entry this reader has, in the default order.
     *
     * @return array<string, array{key: string, label: string, route: string, active: list<string>}>
     */
    private function entries(?User $user): array
    {
        $entries = [
            $this->entry('savings-goals', 'Savings Goals', 'savings-goals.index', ['savings-goals.*']),
            $this->entry('debt-advisor', 'Debt Advisor', 'debt-advisor', ['debt-advisor', 'debts.*']),
        ];

        foreach ($this->modules->enabledFor($user) as $module) {
            $entries[] = $this->entry($module->key(), $module->label(), $module->homeRoute(), $module->routePatterns());
        }

        $entries[] = $this->entry('retirement', 'Retirement', 'retirement.index', ['retirement.*']);

        return array_column($entries, null, 'key');
    }

    /** @return array{key: string, label: string, route: string, active: list<string>} */
    private function entry(string $key, string $label, string $route, array $active): array
    {
        return ['key' => $key, 'label' => $label, 'route' => $route, 'active' => $active];
    }
}
