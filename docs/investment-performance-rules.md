# Investment performance

The investment performance tool answers one question per account: how did the investments do,
once the money moved in and out is set aside? It is an optional tool
(`App\Modules\InvestmentPerformanceModule`, `docs/module-rules.md`). It covers
`app/InvestmentPerformance/`, the two `performance_*` tables and
`resources/views/investment-performance/`.

**It is separate from the portfolio management tool on purpose.** This one is a history of what
each account did, kept month by month for any account with a balance, managed and closed ones
included. That one is a worksheet of what an account holds today. They share an account's name and
little else, so neither reads the other. Not: offering a holdings total as a month's ending
balance, since holdings are priced on whatever day they were typed and a return needs the
statement's figure.

## The shape

- **An account is a lasting record; a month is one calendar month of it.** `performance_accounts`
  names what is followed, `performance_months` (unique on account + year + month) holds what it
  did. Not: one row per account per year, which is what a spreadsheet's yearly tab looks like and
  cannot chain.
- **A benchmark is an account with `is_benchmark`**, entered the same way. It is never in
  *All accounts*, and every account is compared with the **first** benchmark in sort order.
- **Strategy is a label.** Nothing groups or computes on it.
- **The year is the tool's own.** It is clamped with `YearParam::clamp()` and never written to the
  budget's remembered year (the remembered-year rule in `docs/budget-planner-rules.md`): a
  portfolio's year has nothing to do with the budget the planner opens on.

## The carried-balance rule

`starting_balance` is stored only when typed. Null means "what the month before carried", across a
year boundary too, and an account's first month starts at zero. A month carries its ending balance.
One with no ending balance carries its start plus its contributions, less its withdrawals
(`MonthResult::carried()`, the only place this is worked out). Not: the last ending balance alone,
which made the next month count a skipped month's deposit as growth. Any real growth in the skipped
month lands in the next one with an ending balance.

The spreadsheets did this with a formula in every starting cell. Storing the
carried figure instead would freeze it: correcting March's ending balance would leave April
starting from the old one.

Because of it, `PerformanceBook::load()` reads every month of each shown account, not only the
year on screen.

## The month formula, and fees

    return = (ending + withdrawals) ÷ (starting + contributions) − 1

Contributions arrive at the start of the month, withdrawals leave at its end. A month with no
ending balance, or with nothing invested (starting + contributions ≤ 0), has no return.

**Fees are recorded, never subtracted.** A statement's ending balance is already net of them, so
subtracting them again counts them twice. The spreadsheets this replaced recorded fees and left
them out of the formula for the same reason.

`gain = ending − starting − contributions + withdrawals`, so it is net of fees too.

## The chained-return rule

A year's headline return is **time-weighted**: the months chained, `Π(1 + rᵢ) − 1`, over the
months that have a return. So is *All years*, chained across every month.

**Not: adding the monthly returns.** The source spreadsheet's "cumulative" rows summed them, which
drifts from the truth as returns grow and is wrong in sign often enough to mislead (+10% then
−10% sums to 0, and is really −1%).

The year read from its totals in one step, `(end + W) ÷ (start + C) − 1` over the year's figures
(`YearResult::onTotals`), is shown under the monthly grid beside the headline, never instead of
it. It is the figure a one-row-per-year spreadsheet gives, and it is distorted by large mid-year
deposits. It runs from the year's opening balance to its last ending one, and C and W are the money
moved **between those two** (`PerformanceCalculator::covered()`). Not: every deposit typed for the
year. One entered after the last ending balance is in neither balance, and turned a 10% gain into a
loss.

## The combined rule

*All accounts* (`PerformanceCalculator::combine()`) sums each calendar month's resolved figures
across the invested accounts that have that month, then runs the same formulas on the sum. A
month in which any account that has a row lacks its ending balance is left out of the total,
because a total missing a balance is not a total.

## The one-engine and one-loader rules

`App\InvestmentPerformance\PerformanceCalculator` is the only place the arithmetic lives. It is
query-free and takes plain arrays, so it is unit-tested without a database.
`PerformanceBook::load()` is the one loader for all three pages. Returns are fractions everywhere
in PHP, and only `Percent::format()` turns one into text.

## Saving a year

The monthly tab posts all twelve months of one account in one PUT
(`PerformanceMonthController::update`). A month left entirely blank is **deleted**, not stored as
zeros: a zero ending balance is a figure (an emptied account) and a blank one is not. Figures may
not be negative. Money taken out is a withdrawal.

## What it leaves out

- **Price or balance feeds.** Every figure is typed, as ROADMAP's "Holdings, price or
  market-assumption feeds" entry requires.
- **A chart.** The tables come first; a line per account over the year is the obvious next step.
- **Money-weighted return (IRR).** The month formula already treats flows simply; an IRR needs
  dated flows the tool does not ask for.

## Data export

Both tables are in `UserDataManifest`, so the export and restore carry them whether the tool is
on or not (the module rule).
