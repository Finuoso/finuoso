<?php

namespace Tests\Unit;

use App\Enums\LedgerStatusFilter;
use App\Models\Category;
use App\Support\LedgerFilter;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * The one object the ledger page and its export both read, so that the two can
 * never disagree about what is being shown. These cases are the edges where the
 * old inline `! empty()` guards and the new typed properties could part company.
 */
class LedgerFilterTest extends TestCase
{
    public function test_blank_parameters_read_as_no_filter_at_all(): void
    {
        $filter = LedgerFilter::fromArray(['from' => '', 'to' => '', 'category' => '', 'search' => '']);

        $this->assertFalse($filter->isActive());
        $this->assertSame([], $filter->queryParams());
    }

    public function test_a_non_positive_category_id_names_no_category_and_is_ignored(): void
    {
        // Only reachable from a hand-built URL — the picker posts an empty
        // string for "All categories" — but filtering the ledger to nothing is
        // the wrong answer to it.
        $this->assertFalse(LedgerFilter::fromArray(['category' => '0'])->isActive());
        $this->assertNull(LedgerFilter::fromArray(['category' => '0'])->category);
    }

    public function test_a_search_for_the_string_zero_is_a_real_filter(): void
    {
        // The inline guards this replaced used empty(), for which '0' is blank.
        $filter = LedgerFilter::fromArray(['search' => '0']);

        $this->assertTrue($filter->isActive());
        $this->assertSame(['search' => '0'], $filter->queryParams());
    }

    public function test_status_narrows_nothing_until_it_is_set_to_something(): void
    {
        $this->assertFalse(LedgerFilter::fromArray([])->isActive());
        $this->assertFalse(LedgerFilter::fromArray(['status' => 'all'])->isActive());
        $this->assertSame([], LedgerFilter::fromArray(['status' => 'all'])->queryParams());

        foreach (['cleared', 'uncleared'] as $status) {
            $this->assertTrue(LedgerFilter::fromArray(['status' => $status])->isActive(), $status);
            $this->assertSame(['status' => $status], LedgerFilter::fromArray(['status' => $status])->queryParams());
        }

        // A hand-built URL naming a status that does not exist narrows nothing rather
        // than throwing — the view-preference rule's reading, applied here.
        $this->assertSame(LedgerStatusFilter::All, LedgerFilter::fromArray(['status' => 'settled'])->status);
    }

    public function test_to_array_carries_every_key_so_the_view_reads_as_it_always_did(): void
    {
        $this->assertSame(
            ['from', 'to', 'category', 'search', 'status', 'review'],
            array_keys(LedgerFilter::fromArray([])->toArray()),
        );
    }

    public function test_describe_names_the_filter_in_a_sentence(): void
    {
        $categories = new Collection([new Category(['name' => 'Groceries'])]);
        $categories->first()->id = 4;

        $this->assertSame('Everything', (new LedgerFilter)->describe($categories));

        $this->assertSame(
            'Jan 1, 2026 – Mar 31, 2026 · Groceries · “cafe” · Uncleared only',
            (new LedgerFilter('2026-01-01', '2026-03-31', 4, 'cafe', LedgerStatusFilter::Uncleared))->describe($categories),
        );

        $this->assertSame('From Jan 1, 2026', (new LedgerFilter(from: '2026-01-01'))->describe($categories));
        $this->assertSame('Up to Mar 31, 2026', (new LedgerFilter(to: '2026-03-31'))->describe($categories));

        // A category that has since been deleted leaves its clause in force, so
        // the summary must not quietly drop it.
        $this->assertSame('Category #99', (new LedgerFilter(category: 99))->describe($categories));
    }

    /**
     * The ledger's collapsed bar asks what a *subset* of the filter is set to — the
     * fields whose controls the ladder has taken off screen at one width. A control
     * still on the bar states its own value, so naming it again would be noise.
     */
    public function test_describe_can_be_narrowed_to_the_fields_that_are_off_screen(): void
    {
        $categories = new Collection([new Category(['name' => 'Groceries'])]);
        $categories->first()->id = 4;
        $filter = new LedgerFilter('2026-01-01', '2026-03-31', 4, 'cafe', LedgerStatusFilter::Uncleared);

        $this->assertSame('Uncleared only', $filter->describe($categories, ['status']));
        $this->assertSame('“cafe” · Uncleared only', $filter->describe($categories, ['status', 'search']));
        $this->assertSame(
            'Jan 1, 2026 – Mar 31, 2026 · “cafe” · Uncleared only',
            $filter->describe($categories, ['status', 'search', 'from', 'to']),
        );

        // The range is one phrase over two fields and they are one rung, so naming
        // either brings the whole phrase.
        $this->assertSame('Jan 1, 2026 – Mar 31, 2026', $filter->describe($categories, ['from']));

        // Empty rather than "Everything": that word is a claim about the whole filter,
        // and this line only ever speaks for the part of it that is hidden. The view
        // renders nothing at all for an empty one.
        $this->assertSame('', (new LedgerFilter(search: 'cafe'))->describe($categories, ['status']));
        $this->assertSame('', (new LedgerFilter)->describe($categories, ['status', 'search', 'from', 'to']));
    }

    /**
     * One chip per active group, in wording identical to describe() — a chip can never
     * say something the Export modal's "Current filter" line would disagree with,
     * because both read off the same method.
     */
    public function test_chips_lists_one_entry_per_active_group(): void
    {
        $categories = new Collection([new Category(['name' => 'Groceries'])]);
        $categories->first()->id = 4;

        $this->assertSame([], (new LedgerFilter)->chips($categories));

        $filter = new LedgerFilter('2026-01-01', '2026-03-31', 4, 'cafe', LedgerStatusFilter::Uncleared);

        $this->assertSame([
            ['fields' => ['from', 'to'], 'text' => 'Jan 1, 2026 – Mar 31, 2026'],
            ['fields' => ['category'], 'text' => 'Groceries'],
            ['fields' => ['search'], 'text' => '“cafe”'],
            ['fields' => ['status'], 'text' => 'Uncleared only'],
        ], $filter->chips($categories));

        // from/to are one filter and so one chip, whichever half is set.
        $this->assertSame(
            [['fields' => ['from', 'to'], 'text' => 'From Jan 1, 2026']],
            (new LedgerFilter(from: '2026-01-01'))->chips($categories),
        );
    }

    public function test_query_params_without_drops_only_the_named_fields(): void
    {
        $filter = new LedgerFilter('2026-01-01', '2026-03-31', 4, 'cafe', LedgerStatusFilter::Uncleared);

        $this->assertSame(
            ['category' => '4', 'search' => 'cafe', 'status' => 'uncleared'],
            $filter->queryParamsWithout(['from', 'to']),
        );
        $this->assertSame($filter->queryParams(), $filter->queryParamsWithout(['nonexistent']));
        $this->assertSame([], (new LedgerFilter)->queryParamsWithout(['category']));
    }
}
