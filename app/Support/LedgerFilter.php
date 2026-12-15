<?php

namespace App\Support;

use App\Enums\LedgerStatusFilter;
use App\Enums\TransactionStatus;
use App\Models\Category;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * The ledger's six filters, in one place.
 *
 * They used to live inline in LedgerController::index() — the validation rules,
 * the "is anything set" derivation and five where clauses. The export needs the
 * *identical* query, and a second copy would drift: an export that quietly
 * disagrees with the page it was launched from is a wrong answer with no
 * symptom, which is the failure mode this class exists to make impossible.
 *
 * Deliberately not an Eloquent scope. The modal needs describe() and
 * queryParams() as well as the query itself, and a scope is only the query.
 */
final class LedgerFilter
{
    public function __construct(
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        public readonly ?int $category = null,
        public readonly ?string $search = null,
        public readonly LedgerStatusFilter $status = LedgerStatusFilter::All,
        // The bank-sync review queue: rows a feed wrote that nobody has given a
        // category yet (Transaction::scopeNeedsCategory). It was a bare parameter
        // on the phone's listing while the page had no control for it; the page
        // draws one now, so it is a field like the rest and the two cannot differ.
        public readonly bool $review = false,
    ) {}

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'category' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::enum(LedgerStatusFilter::class)],
            'review' => ['nullable', 'boolean'],
        ];
    }

    public static function fromRequest(Request $request): self
    {
        $filters = $request->validate(self::rules());

        // The status filter was a boolean named `uncleared` until 2026-09. A link from
        // before then — a bookmark is the only way one survives — validates perfectly
        // well against the rules above, since validate() simply drops the key it does
        // not know, and would come back as an *unfiltered* page with nothing saying the
        // filter had been discarded. Translating it is four lines; the silent version
        // of this is exactly the failure this class exists to make impossible. Delete
        // once no such link can plausibly still be in use.
        if (! isset($filters['status']) && $request->boolean('uncleared')) {
            $filters['status'] = LedgerStatusFilter::Uncleared->value;
        }

        return self::fromArray($filters);
    }

    /** @param  array<string, mixed>  $filters */
    public static function fromArray(array $filters): self
    {
        $value = fn (string $key) => ($filters[$key] ?? '') === '' ? null : $filters[$key];

        // A non-positive category id names no category, so it is read as
        // absent rather than applied — the page's picker posts an empty string
        // for "All categories", and this only catches a hand-built URL. Note
        // `search` is deliberately *not* guarded the same way: these clauses
        // used to be written with empty(), which silently ignored a search for
        // the literal string "0".
        $category = $value('category') === null ? null : (int) $value('category');

        return new self(
            from: $value('from'),
            to: $value('to'),
            category: $category > 0 ? $category : null,
            search: $value('search'),
            // An unrecognized status reads as All rather than throwing, the same way
            // an unrecognized view preference does: a hand-built URL should narrow
            // nothing, not 500.
            status: LedgerStatusFilter::tryFrom((string) ($value('status') ?? '')) ?? LedgerStatusFilter::All,
            review: filter_var($value('review'), FILTER_VALIDATE_BOOLEAN),
        );
    }

    /**
     * The six clauses, verbatim from the page. Takes and returns the builder so
     * a caller can keep chaining.
     */
    public function apply(Builder $query): Builder
    {
        if ($this->from !== null) {
            $query->where('date', '>=', $this->from);
        }
        if ($this->to !== null) {
            $query->where('date', '<=', $this->to);
        }
        if ($this->category !== null) {
            // Also matches a split transaction whose relevant category only
            // appears in one of its split rows, not its own (untouched,
            // possibly stale) category_id.
            $query->where(fn ($q) => $q->where('category_id', $this->category)
                ->orWhereHas('splits', fn ($s) => $s->where('category_id', $this->category)));
        }
        if ($this->search !== null) {
            $query->where(function ($q) {
                $q->where('payee', 'like', '%'.$this->search.'%')
                    ->orWhere('memo', 'like', '%'.$this->search.'%');
            });
        }
        // Uncleared is *not cleared* rather than TransactionStatus::Uncleared, which is
        // how the boolean this replaced always behaved: a Pending row is one a reader
        // filtering for unsettled money wants to see, so it must not fall between the
        // two options. See App\Enums\LedgerStatusFilter.
        if ($this->status === LedgerStatusFilter::Cleared) {
            $query->where('status', TransactionStatus::Cleared);
        } elseif ($this->status === LedgerStatusFilter::Uncleared) {
            $query->where('status', '!=', TransactionStatus::Cleared);
        }
        if ($this->review) {
            $query->needsCategory();
        }

        return $query;
    }

    /** Whether the ledger is showing a narrowed view — the page's old $filtered. */
    public function isActive(): bool
    {
        return $this->from !== null
            || $this->to !== null
            || $this->category !== null
            || $this->search !== null
            || $this->status->isActive()
            || $this->review;
    }

    /**
     * Every key, present even when unset, so the view's `$filters['from'] ?? ''`
     * reads exactly as it did when this was a validate() return.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'category' => $this->category,
            'search' => $this->search,
            // Null rather than 'all' for the case that narrows nothing, so it reads
            // like every other unset key here and queryParams() drops it from a URL.
            'status' => $this->status->isActive() ? $this->status->value : null,
            // Null rather than false, for the same reason.
            'review' => $this->review ? true : null,
        ];
    }

    /**
     * Only what is actually set, for building a URL. An export link carries the
     * ledger's own parameter names, so "the filter I am looking at" needs no
     * translation on either end.
     *
     * @return array<string, string>
     */
    public function queryParams(): array
    {
        return array_map(
            fn ($v) => is_bool($v) ? '1' : (string) $v,
            array_filter($this->toArray(), fn ($v) => $v !== null && $v !== false),
        );
    }

    /**
     * queryParams() with one filter's own keys dropped — the base a ledger filter chip's
     * clear link is built from, so clicking it drops only that filter and keeps the rest.
     *
     * @param  list<string>  $fields
     * @return array<string, string>
     */
    public function queryParamsWithout(array $fields): array
    {
        return Arr::except($this->queryParams(), $fields);
    }

    /**
     * The five groups a chip can name, and the fields each one clears together. The date
     * range is two fields but one chip — describe() already phrases it as one clause, and
     * a reader who set a range thinks of it as one filter, not two.
     *
     * @var array<string, list<string>>
     */
    private const CHIP_GROUPS = [
        'dateRange' => ['from', 'to'],
        'category' => ['category'],
        'search' => ['search'],
        'status' => ['status'],
        'review' => ['review'],
    ];

    /**
     * One chip per active filter, in the order the bar and the modal draw them. Reuses
     * describe()'s own wording for each group so a chip can never say something the Export
     * modal's "Current filter" line, or the filter itself, would disagree with.
     *
     * @param  Collection<int, Category>  $categories
     * @return list<array{fields: list<string>, text: string}>
     */
    public function chips(Collection $categories): array
    {
        $chips = [];

        foreach (self::CHIP_GROUPS as $fields) {
            $text = $this->describe($categories, $fields);

            if ($text !== '') {
                $chips[] = ['fields' => $fields, 'text' => $text];
            }
        }

        return $chips;
    }

    /**
     * A one-line summary, so a reader is not asked to remember what is narrowing the
     * page. Two callers want two different things from it, which is what $only is for.
     *
     * The Export modal's "Current filter" option passes nothing and gets the whole
     * filter described, with "Everything" when none of it is set — that option has to
     * name what it will export even when that is the lot.
     *
     * The ledger's collapsed bar passes the fields whose controls the filter ladder has
     * taken off screen at one width (see App\Support\LedgerFilterLadder) and gets only
     * those described, or an empty string when none of *them* is set. A visible control
     * states its own value, so repeating it would be noise; and "Everything" here would
     * be a claim about the whole filter made by a line that only speaks for part of it.
     *
     * @param  Collection<int, Category>  $categories
     * @param  list<string>|null  $only  Field names to describe; null describes all.
     */
    public function describe(Collection $categories, ?array $only = null): string
    {
        $wanted = fn (string ...$fields) => $only === null
            || array_intersect($fields, $only) !== [];

        $parts = [];

        // The range is one phrase over two fields, and the two are one rung of the
        // ladder, so they are named or omitted together.
        if ($wanted('from', 'to')) {
            if ($this->from !== null && $this->to !== null) {
                $parts[] = self::day($this->from).' – '.self::day($this->to);
            } elseif ($this->from !== null) {
                $parts[] = 'From '.self::day($this->from);
            } elseif ($this->to !== null) {
                $parts[] = 'Up to '.self::day($this->to);
            }
        }

        if ($wanted('category') && $this->category !== null) {
            // A category that no longer exists leaves the clause in force, so
            // name it as an id rather than dropping it from the summary.
            $parts[] = $categories->firstWhere('id', $this->category)?->name
                ?? 'Category #'.$this->category;
        }

        if ($wanted('search') && $this->search !== null) {
            $parts[] = '“'.$this->search.'”';
        }

        if ($wanted('status') && $this->status->isActive()) {
            $parts[] = $this->status->summary();
        }

        if ($wanted('review') && $this->review) {
            $parts[] = 'From the bank, no category yet';
        }

        if ($parts !== []) {
            return implode(' · ', $parts);
        }

        return $only === null ? 'Everything' : '';
    }

    private static function day(string $date): string
    {
        return Carbon::parse($date)->format('M j, Y');
    }
}
