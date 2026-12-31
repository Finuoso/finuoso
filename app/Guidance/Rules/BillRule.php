<?php

namespace App\Guidance\Rules;

use App\Bills\BillWatch;
use App\Guidance\Arrival;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use Illuminate\Support\Collection;

/**
 * What the three bill rules share: they read App\Bills\BillWatch, which puts a
 * bill in one list at most, and an answer stands until a bill or a date it did
 * not name turns up. They speak only about bills the reader saved, never about
 * a merchant the ledger merely repeats.
 *
 * Each body names its bill, because /guidance shows the rule's label in place of
 * the title.
 */
abstract class BillRule extends GuidanceRule
{
    public function __construct(protected BillWatch $watch) {}

    public function helpKey(): ?string
    {
        return 'bills';
    }

    /** Back for a record the dismissed nudge did not name, debt-unplanned's test. */
    public function rearms(Nudge $nudge, array $answered): bool
    {
        return isset($answered['records']) && array_diff($nudge->context['records'], $answered['records']) !== [];
    }

    /**
     * One bill lands on its row. Several land on the page with theirs marked
     * (the arrival rule in docs/guidance-framework.md).
     *
     * @param  Collection<int, array<string, mixed>>  $found
     */
    protected function url(Collection $found): string
    {
        return $found->count() === 1
            ? route('bills.index').'#bill'.$found[0]['bill']->id
            : Arrival::url(route('bills.index'), $this->key());
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $found
     * @param  callable(array<string, mixed>): string  $record  names one bill and what is being said of it
     * @return array{bill_ids: list<int>, records: list<string>}
     */
    protected function about(Collection $found, callable $record): array
    {
        return [
            'bill_ids' => $found->map(fn (array $row) => $row['bill']->id)->values()->all(),
            'records' => $found->map(fn (array $row) => $row['bill']->id.':'.$record($row))->values()->all(),
        ];
    }

    /** @param  Collection<int, array<string, mixed>>  $found */
    protected function names(Collection $found): string
    {
        return $found->map(fn (array $row) => $row['bill']->name)->join(', ', ' and ');
    }
}
