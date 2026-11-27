<?php

namespace App\Support;

use App\Models\Account;

/**
 * A column layout the app already knows about, and where it came from — the two
 * facts the import preview needs to decide both what to preselect and what to
 * say about it.
 *
 * The distinction it carries is the same one CategoryMatcher draws between
 * resolve() and suggest(). A layout saved for *this* account against *this*
 * header row is a decision the user already made about this exact file, so it
 * is applied and merely reported. One borrowed from another of their accounts
 * is a guess — the header rows match, but a generic header row is not proof the
 * two files come from the same institution, and the sign convention is the part
 * that would be wrong — so it is preselected and asks to be checked. Confirming
 * it is the act of leaving it alone and pressing Import, exactly as with a
 * suggested category.
 */
final readonly class RememberedLayout
{
    /**
     * @param  array<string, int|bool>  $mapping
     * @param  ?Account  $source  null when the layout is this account's own
     */
    public function __construct(
        public array $mapping,
        public ?Account $source = null,
    ) {}

    public function isBorrowed(): bool
    {
        return $this->source !== null;
    }
}
