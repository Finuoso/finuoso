<?php

namespace App\Models;

use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InsuranceLineItem extends Model
{
    use BelongsToUser, HasFactory;

    /**
     * The growth a row added in the needs grid opens at, %/yr: the guided
     * setup's rate for an ordinary cost. Only the form's opening value; a
     * cleared box still stores 0, which is an answer (the controller's rule).
     */
    public const DEFAULT_GROWTH_PCT = 3;

    protected $fillable = [
        'scenario_id', 'name', 'kind', 'base_amount', 'growth_pct',
        'apr_pct', 'monthly_payment', 'withdrawal_pct', 'start_year', 'end_year',
        'linked_type', 'linked_id', 'sort_order', 'note',
    ];

    /** Share of the projected retirement balance drawn per year, when none is set. */
    public const DEFAULT_WITHDRAWAL_PCT = 4.0;

    protected function casts(): array
    {
        return [
            'kind' => InsuranceLineItemKind::class,
            'base_amount' => 'decimal:2',
            'growth_pct' => 'decimal:4',
            'apr_pct' => 'decimal:4',
            'monthly_payment' => 'decimal:2',
            'withdrawal_pct' => 'decimal:4',
            'start_year' => 'integer',
            'end_year' => 'integer',
            'linked_type' => InsuranceLineItemLink::class,
            'sort_order' => 'integer',
        ];
    }

    public function scenario(): BelongsTo
    {
        return $this->belongsTo(InsuranceScenario::class, 'scenario_id');
    }

    public function yearOverrides(): HasMany
    {
        return $this->hasMany(InsuranceYearOverride::class, 'line_item_id');
    }

    public function isLinked(): bool
    {
        return $this->linked_type !== null;
    }

    /** Standalone liability whose per-year value is an amortization schedule. */
    public function amortizes(): bool
    {
        return $this->kind === InsuranceLineItemKind::Liability
            && ! $this->isLinked()
            && ($this->apr_pct !== null || $this->monthly_payment !== null);
    }

    /**
     * What a linked ledger account is worth to *this* row.
     *
     * The account link is the one two-sided source, so the kind picks the
     * direction: an asset reads what is in the account, everything else reads
     * what is owed on it. One method because two callers need the same answer —
     * InsuranceNeedsProjector while projecting, and AccountLinkReleaser while
     * freezing the figure as Accounts is switched off. They carried the same
     * formula twice while it had only one side, and a two-sided copy is a
     * standing invitation to drift.
     */
    public function accountValue(Account $account): float
    {
        $balance = (float) $account->currentBalance();

        return $this->kind === InsuranceLineItemKind::Asset
            ? round(max(0.0, $balance), 2)
            : round(max(0.0, -$balance), 2);
    }

    /**
     * Whether this row applies in a given year.
     *
     * A link that owns its timing already answers the question — a drawdown
     * starts when you retire — so the window is ignored rather than intersected
     * with it, which would give the same question two places to be answered.
     */
    public function appliesInYear(int $year): bool
    {
        if ($this->linked_type?->ownsTiming()) {
            return true;
        }

        return ($this->start_year === null || $year >= $this->start_year)
            && ($this->end_year === null || $year <= $this->end_year);
    }
}
