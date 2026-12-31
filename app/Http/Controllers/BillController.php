<?php

namespace App\Http\Controllers;

use App\Bills\BillFinder;
use App\Enums\BillFrequency;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Category;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use App\Support\UserClock;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Bills & Subscriptions: what comes round, when it is next due and what it
 * costs a year. docs/bills-rules.md.
 */
class BillController extends Controller
{
    public function __construct(private readonly BillFinder $finder) {}

    public function index(): View
    {
        $today = UserClock::today();

        $bills = Bill::forUser()
            ->with(['dates', 'category', 'account', 'lines.category'])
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
            'today' => $today,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        (new Bill(Arr::except($data, 'next_due_on')))
            ->forceFill([
                'anchor_on' => Carbon::parse($data['next_due_on']),
                // Sent by a bill added from a suggestion, so matching knows the
                // merchant whatever the reader calls it.
                'merchant_key' => $request->validate(['merchant' => ['nullable', 'string', 'max:191']])['merchant'] ?? null,
            ])
            ->save();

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
            $bill->fill(Arr::except($data, 'next_due_on'));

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
        });

        return redirect()->route('bills.index')->with('status', $bill->isPaycheck() ? 'Paycheck updated.' : 'Bill updated.');
    }

    /** Pause, end, or start again. The record and its history stay either way. */
    public function state(Request $request, Bill $bill): RedirectResponse
    {
        $this->owns($bill);
        $state = $request->validate(['state' => ['required', Rule::in(['active', 'paused', 'ended'])]])['state'];

        DB::transaction(fn () => match ($state) {
            'paused' => $bill->pause(),
            'ended' => $bill->end(),
            'active' => $bill->restart(),
        });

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
        $request->merge(['amount_varies' => $request->boolean('amount_varies')]);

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
        ];

        // A paycheck's figures and categories are its lines, saved from a
        // deposit. A posted one is not a decision anybody made here.
        if ($bill?->isPaycheck()) {
            $rules = Arr::except($rules, ['amount', 'amount_varies', 'category_id', 'account_id']);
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

        return ['second_day' => $data['frequency'] === BillFrequency::Semimonthly->value ? $data['second_day'] : null] + $data;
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
