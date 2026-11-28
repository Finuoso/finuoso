<?php

namespace App\Dashboard;

use App\Models\DashboardWidget;

abstract class WidgetType
{
    abstract public function key(): string;

    abstract public function label(): string;

    abstract public function description(): string;

    /** Data array handed to the widget's Blade partial as $data. */
    abstract public function data(DashboardWidget $widget): array;

    /**
     * True for widgets that have nothing to show without the account ledger. They
     * are hidden from the dashboard and the add-modal for users who have turned
     * Accounts off — filtered at the consumers rather than removed from
     * WidgetRegistry, so an already-saved row of this type still resolves (and
     * reappears intact) instead of blowing up on an unknown key.
     */
    public function requiresAccounts(): bool
    {
        return false;
    }

    /**
     * The optional tool (App\Modules) this belongs to, or null for the core. A
     * module's surfaces are filtered by the registry's available() exactly as
     * requiresAccounts() ones are — never removed from TYPES, so a saved row or a
     * stale link still resolves. See docs/module-rules.md.
     */
    public function module(): ?string
    {
        return null;
    }

    /** Validation rules for the settings payload, keyed 'settings.x'. Empty = not configurable. */
    public function settingsRules(): array
    {
        return [];
    }

    /** Name of the single settings field the add-modal picker fills, e.g. 'account_id'. */
    public function configField(): ?string
    {
        return null;
    }

    /** [value => label] choices for the add-modal picker. */
    public function configOptions(): array
    {
        return [];
    }

    public function isConfigurable(): bool
    {
        return $this->configField() !== null;
    }

    /** Card-header title; configurable widgets override to name their subject. */
    public function title(DashboardWidget $widget): string
    {
        return $this->label();
    }

    public function view(): string
    {
        return 'dashboard.widgets.'.$this->key();
    }
}
