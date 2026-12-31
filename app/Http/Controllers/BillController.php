<?php

namespace App\Http\Controllers;

use App\Bills\BillBudget;
use App\Bills\BillFinder;
use App\Bills\BillMatcher;
use App\Bills\BillWatch;
use App\Enums\BillFrequency;
use App\Guidance\Arrival;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\RemoteAccount;
use App\Services\GuidanceEvaluator;
use App\Support\CurrentUser;
use App\Support\MerchantNormalizer;
use App\Support\Money;
use App\Support\NumericInput;
use App\Support\UserClock;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Bills & Subscriptions: what comes round, when it is next due and what it
 * costs a year. docs/bills-rules.md.
 */
class BillController extends Controller
{
    /** How far ahead a reminder may be asked for, in days. */
    public const REMIND = [3 => '3 days before', 7 => 'A week before', 14 => 'Two weeks before', 30 => 'A month before'];

    public function __construct(private readonly BillFinder $finder, private readonly BillMatcher $matcher, private readonly BillWatch $watch, private readonly GuidanceEvaluator $guidance) {}

    public function index(Request $request): View
    {
        $today = UserClock::today();

        $bills = Bill::forUser()
            ->with(['dates.transaction.splits', 'category', 'account', 'lines.category'])
            ->orderBy('name')->get()
            ->map(fn (Bill $bill) => ['bill' => $bill, 'agenda' => $bill->agenda($today)]);

        // One with nothing left to come before its end date has ended, whether
        // the reader ended it or the date passed.
        [$stopped, $active] = $bills->partition(
            fn (array $row) => $row['bill']->isPaused() || $row['agenda']->next === null,
        );

        // Paychecks are listed on their own and counted in no total here.
        [$paychecks, $active] = $active->partition(fn (array $row) => $row['bill']->isPaycheck());

        return view('bills.index', [
            'paychecks' => $paychecks->sortBy(fn (array $row) => $row['agenda']->current()->on->toDateString())->values(),
            'active' => $active->sortBy(fn (array $row) => $row['agenda']->current()->on->toDateString())->values(),
            'stopped' => $stopped->values(),
            'suggestions' => $this->finder->suggestions($today),
            'annual' => round($active->sum(fn (array $row) => $row['bill']->annual()), 2),
            'categories' => Category::forUser()->moneyOut()->ordered()->get(),
            'accounts' => Account::visible()->ordered()->get(),
            'budgeted' => $this->budgetedElsewise($bills->pluck('bill'), $today->year),
            'handKept' => $this->handKept(),
            'prices' => $active->mapWithKeys(fn (array $row) => [$row['bill']->id => BillWatch::newPrice($row['bill'], $row['agenda'])]),
            'lastSeen' => $active->mapWithKeys(fn (array $row) => [$row['bill']->id => $this->watch->lastSeen($row['bill'], $row['agenda'], $today)]),
            'arrival' => Arrival::fromRequest($request, $this->guidance, []),
            'today' => $today,
        ]);
    }

    /**
     * This year's budget items whose bill now comes to something else, by bill,
     * for a line under it that opens the item.
     *
     * @param  Collection<int, Bill>  $bills
     * @return Collection<int, Collection<int, BudgetItem>>
     */
    private function budgetedElsewise(Collection $bills, int $year): Collection
    {
        return BudgetItem::query()->whereIn('bill_id', $bills->pluck('id'))
            ->whereHas('budget', fn ($budget) => $budget->forUser()->where('year', $year))
            ->with(['budget.category', 'bill.lines', 'bill.dates'])->get()
            ->filter(fn (BudgetItem $item) => BillBudget::newFigure($item) !== null)
            ->groupBy('bill_id');
    }

    /**
     * Accounts no bank feed writes to, where the reader enters payments. Record
     * payment on a fed one would put the payment in twice.
     *
     * @return list<int>
     */
    private function handKept(): array
    {
        return Account::visible()->where('active', true)
            ->whereNotIn('id', RemoteAccount::query()->whereNotNull('account_id')->select('account_id'))
            ->pluck('id')->all();
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $bill = (new Bill(Arr::except($data, ['next_due_on', 'merchant'])))->forceFill([
            'anchor_on' => Carbon::parse($data['next_due_on']),
            'merchant_key' => $this->merchantKey($data),
        ]);
        $bill->save();
        $this->matcher->billSaved($bill);

        return redirect()->route('bills.index')->with('status', 'Bill added.');
    }

    public function update(Request $request, Bill $bill): RedirectResponse
    {
        $this->owns($bill);
        $data = $this->validated($request, $bill);

        $today = UserClock::today();
        $nextDue = Carbon::parse($data['next_due_on']);
        $shown = $bill->nextDueOn($today);
        $ended = $bill->hasEnded($today);

        DB::transaction(function () use ($bill, $data, $today, $nextDue, $shown, $ended) {
            $bill->fill(Arr::except($data, ['next_due_on', 'merchant']));
            // Not asked for with Accounts off, and kept.
            if (array_key_exists('merchant', $data)) {
                $bill->forceFill(['merchant_key' => $this->merchantKey($data)]);
            }

            // The schedule restarts only when the reader changed it. Saving the
            // date the form was opened with keeps the anchor, which is what
            // remembers that a bill shown as due February 28 is due on the 31st.
            if ($bill->isDirty(['frequency', 'second_day']) || ! $nextDue->isSameDay($shown)) {
                $bill->startFrom($nextDue);
            } elseif ($ended && $bill->isDirty('ends_on')) {
                // Brought back by its end date: see Bill::restart().
                $bill->forceFill(['active_from' => $today]);
            }

            $bill->save();
            $this->matcher->billSaved($bill);
        });
        $this->guidance->forget($request->user());

        return redirect()->route('bills.index')->with('status', $bill->isPaycheck() ? 'Paycheck updated.' : 'Bill updated.');
    }

    /**
     * Take the price the bill was last paid at. The figure is posted so that a
     * page left open over a newer payment cannot save one nobody was shown.
     */
    public function price(Request $request, Bill $bill): RedirectResponse
    {
        $this->owns($bill);
        $price = BillWatch::newPrice($bill, $bill->agenda());

        if ($price === null || Money::plain($price) !== $request->input('amount')) {
            return redirect()->route('bills.index')->with('status', 'That price has changed since. Look again before using it.');
        }

        $bill->update(['amount' => $price]);
        $this->guidance->forget($request->user());

        return redirect()->route('bills.index')->with('status', "{$bill->name} is now ".Number::currency($price).'.');
    }

    /** Pause, end, or start again. The record and its history stay either way. */
    public function state(Request $request, Bill $bill): RedirectResponse
    {
        $this->owns($bill);
        $state = $request->validate(['state' => ['required', Rule::in(['active', 'paused', 'ended'])]])['state'];

        DB::transaction(function () use ($bill, $state) {
            match ($state) {
                'paused' => $bill->pause(),
                'ended' => $bill->end(),
                'active' => $bill->restart(),
            };
            $this->matcher->billSaved($bill);
        });
        // The answer to a bill not seen since: the guidance cache rule.
        $this->guidance->forget($request->user());

        $what = $bill->isPaycheck() ? 'Paycheck' : 'Bill';

        return redirect()->route('bills.index')->with('status', match ($state) {
            'paused' => "{$what} paused.",
            'ended' => "{$what} ended.",
            'active' => "{$what} started again.",
        });
    }

    public function destroy(Bill $bill): RedirectResponse
    {
        $this->owns($bill);
        $bill->delete();

        return redirect()->route('bills.index')->with('status', $bill->isPaycheck() ? 'Paycheck deleted.' : 'Bill deleted.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Bill $bill = null): array
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), ['amount']));
        $request->merge(['amount_varies' => $request->boolean('amount_varies'), 'trial' => $request->boolean('trial')]);

        $categories = Category::forUser()->moneyOut()->pluck('id');

        // An end date is checked against the next due date only when it is
        // being set: an ended bill's end date is behind it, and renaming one
        // must not be refused over that.
        $settingEnd = $request->input('ends_on') !== $bill?->ends_on?->toDateString();

        $rules = [
            'name' => ['required', 'string', 'max:60'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'amount_varies' => ['boolean'],
            'frequency' => ['required', Rule::enum(BillFrequency::class)],
            'next_due_on' => ['required', 'date_format:Y-m-d', 'after:1999-12-31', 'before:2100-01-01'],
            'trial' => ['boolean'],
            'remind_days' => ['nullable', 'integer', Rule::in(array_keys(self::REMIND))],
            'second_day' => self::secondDayRules('frequency', $request->input('next_due_on')),
            'ends_on' => array_filter([
                'nullable', 'date_format:Y-m-d', 'before:2100-01-01',
                $settingEnd ? 'after_or_equal:next_due_on' : null,
            ]),
            // Asked for only when there is one to pick: an account with no
            // categories yet can still write its bills down.
            'category_id' => [$categories->isEmpty() ? 'nullable' : 'required', 'integer', Rule::in($categories)],
            // Prohibited rather than ignored with Accounts off (the accounts-off
            // rule). The key is then absent, so an existing link is left alone.
            'account_id' => [
                CurrentUser::accountsEnabled() ? 'nullable' : 'prohibited', 'integer',
                Rule::in(Account::visible()->pluck('id')),
            ],
            'note' => ['nullable', 'string', 'max:2000'],
            'merchant' => ['sometimes', 'nullable', 'string', 'max:191'],
        ];

        // A paycheck's figures and categories are its lines, saved from a
        // deposit. A posted one is not a decision anybody made here.
        if ($bill?->isPaycheck()) {
            $rules = Arr::except($rules, ['amount', 'amount_varies', 'trial', 'remind_days', 'category_id', 'account_id']);
        }

        $data = $request->validate($rules, [
            'second_day.required_if' => 'Choose the other day of the month.',
            'ends_on.after_or_equal' => 'The end date is before the next due date.',
        ], [
            'next_due_on' => 'next due date',
            'ends_on' => 'end date',
            'category_id' => 'category',
            'account_id' => 'account',
        ]);

        // Kept only where it can speak: see BillWatch::isReminderDue().
        if (! $bill?->isPaycheck() && ! $data['trial'] && ! BillFrequency::from($data['frequency'])->isSeldom()) {
            $data['remind_days'] = null;
        }

        return ['second_day' => $data['frequency'] === BillFrequency::Semimonthly->value ? $data['second_day'] : null] + $data;
    }

    /** The payee the reader gave, as a merchant, or null to go by the bill's name. */
    private function merchantKey(array $data): ?string
    {
        $key = mb_substr(MerchantNormalizer::key((string) ($data['merchant'] ?? '')), 0, 191);

        return $key === '' ? null : $key;
    }

    /**
     * The other day of something that comes twice a month: asked for then and
     * ignored otherwise, and never one that falls on the same date as the first.
     *
     * @return list<mixed>
     */
    public static function secondDayRules(string $frequencyField, mixed $first): array
    {
        return [
            'exclude_unless:'.$frequencyField.','.BillFrequency::Semimonthly->value,
            'required_if:'.$frequencyField.','.BillFrequency::Semimonthly->value,
            'integer', 'between:1,31',
            function (string $attribute, mixed $value, Closure $fail) use ($first) {
                if (is_string($first) && Carbon::hasFormat($first, 'Y-m-d') && BillFrequency::daysCollide(Carbon::parse($first), (int) $value)) {
                    $fail('Choose a day further from the first one. In a short month these two would be the same day.');
                }
            },
        ];
    }

    private function owns(Bill $bill): void
    {
        abort_unless($bill->user_id === CurrentUser::id(), 404);
    }
}
