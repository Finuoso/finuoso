<?php

namespace App\Modules;

use App\Models\User;

/**
 * One optional planning tool — an "app" a user turns on from Settings → Tools.
 *
 * A module is **visibility only**, the accounts-off rule made general: turning one
 * off never touches a row it owns, so turning it back on restores everything. What
 * hides is declared on the surface, not here — a widget, guidance rule or explainer
 * answers `module()` with this key and its registry's `available()` filters on it,
 * exactly as `requiresAccounts()` already works. This class holds what only the
 * module itself can say: its name, where its pages are, and what elsewhere in the
 * app still reads from it and has to be released before it can go.
 *
 * The contract is internal on purpose. A new tool is a class here, a line in
 * ModuleRegistry::TYPES and a `module:<key>` route group; see docs/module-rules.md
 * before promoting any of this to something a package outside the repo builds on.
 */
abstract class Module
{
    abstract public function key(): string;

    abstract public function label(): string;

    /** One sentence for the Tools tab: what the tool is for, not how it works. */
    abstract public function description(): string;

    /** The help topic that explains the tool. Help is never filtered, so this always resolves. */
    abstract public function helpKey(): string;

    /** The route the nav entry and the Tools tab's "Open" link go to. */
    abstract public function homeRoute(): string;

    /** Route-name patterns that mark the nav entry active (`request()->routeIs()`). */
    abstract public function routePatterns(): array;

    /**
     * What a core feature still reads out of this module, one sentence per record,
     * for the confirm modal turning it off. Empty means nothing has to be released.
     *
     * @return list<string>
     */
    public function linkedRecords(User $user): array
    {
        return [];
    }

    /**
     * Detach every record linkedRecords() named, freezing each at what it reads
     * today — the AccountLinkReleaser shape. Only called inside the disable.
     */
    public function releaseLinks(User $user): void {}
}
