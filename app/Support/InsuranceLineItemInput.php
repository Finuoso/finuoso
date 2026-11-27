<?php

namespace App\Support;

use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;

/**
 * The rules a posted line item obeys *after* validation has had its say.
 *
 * Extracted from InsuranceLineItemController::validated() when the guided setup
 * became a second writer. Every rule here is silent: a field the kind or the link
 * makes meaningless is nulled (or, for growth, zeroed) on the way in rather than
 * ignored on the way out, so the stored row says what it means. That is exactly
 * the sort of thing two
 * writers drift on — the modal would keep nulling `withdrawal_pct` and the
 * wizard would quietly store one on a row that can never apply it, and nothing
 * on screen would ever say so.
 *
 * Pure and static: it takes an already-validated array and the two enums the
 * caller has already resolved, and returns the array to write. It performs no
 * validation of its own — `linked_type` being refused for a kind that serves no
 * link is a validation rule, and stays one, because a 422 naming the field is a
 * better answer than a silent drop.
 */
class InsuranceLineItemInput
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalize(array $data, ?InsuranceLineItemKind $kind, ?InsuranceLineItemLink $link): array
    {
        $isLiability = $kind === InsuranceLineItemKind::Liability;

        // Only an id-bearing link points at a record; anything else carries no id.
        $data['linked_id'] ??= null;
        // No sort_order default: a position is the writer's to decide (the end of
        // the row's section on create, untouched on edit), and a default here
        // would put every edited row back at the top.
        // Blank means no growth, which is what 0 already stores — the column is
        // NOT NULL default 0, so a cleared box is filled rather than rejected.
        $data['growth_pct'] ??= 0;
        // A liability is the one growthless kind: its shape comes from being
        // paid down, not from being inflated. The modal hides the field and the
        // projector ignores it, so a stored rate could only ever mislead.
        if ($isLiability) {
            $data['growth_pct'] = 0;
        }

        // Amortization terms only apply to a standalone liability; a linked one
        // takes its schedule from the link.
        $standalone = $isLiability && $link === null;
        $data['apr_pct'] = $standalone ? ($data['apr_pct'] ?? null) : null;
        $data['monthly_payment'] = $standalone ? ($data['monthly_payment'] ?? null) : null;

        // A withdrawal rate is meaningless without a drawdown to apply it to.
        $data['withdrawal_pct'] = $link === InsuranceLineItemLink::RetirementIncome
            ? ($data['withdrawal_pct'] ?? null)
            : null;

        // A link that owns its timing already says when the row starts, so a
        // window would be a second answer to the same question.
        if ($link?->ownsTiming()) {
            $data['start_year'] = null;
            $data['end_year'] = null;
        } else {
            $data['start_year'] ??= null;
            $data['end_year'] ??= null;
        }

        return $data;
    }
}
