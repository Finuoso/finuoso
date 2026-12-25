# Portfolio management

The portfolio tool lists what each investment account holds against what the user means it to
hold, and says what to buy or sell to get back. It is an optional tool
(`App\Modules\PortfolioModule`, `docs/module-rules.md`). It covers `app/Portfolio/`, the three
`portfolio_*` tables and `resources/views/portfolio/`.

**It is separate from the investment performance tool on purpose.** This one is a worksheet of what
an account holds today, overwritten as it changes, for accounts whose holdings the user chooses.
That one is a month-by-month history of what any account did. They share an account's name and
little else, so neither reads the other. Which holdings drove a return is a question for neither:
it would need a history of holdings, and this tool keeps none.

## The shape

- **An account** (`portfolio_accounts`) has holdings, uninvested `cash`, a `trade_threshold_pct`
  and an optional `group_name` for the Overview's subtotals.
- **A holding** (`portfolio_holdings`) has a sleeve label, an `AssetClass` (the retirement
  planner's stocks/bonds/cash enum, reused rather than duplicated), an optional symbol, shares,
  a typed price with the date it was read, an optional cost per share and a `target_pct`.
- **A target** (`portfolio_targets`, one per user) is the stock share aimed for across every
  account. Bonds and cash are the rest.

## The target rule

`target_pct` is a share of the **whole account, cash included**, not of a sleeve. So a sleeve's
target is the sum of its holdings' and is never stored, and the cash target is
`max(0, 100% − Σ targets)`. Not: a stored sleeve target beside the holdings' own, which the
spreadsheet this replaced kept and which could disagree with its rows.

Targets past 100% are allowed and shown (an amber alert on the worksheet), the giving tool's
over-plan rule: blocking the save would stop someone mid-way through moving a target from one fund
to another.

## The threshold rule

A holding is traded when `|target − actual| > threshold`, **strictly more than**, in percentage
points of the account. The trade goes all the way back to target (`amount = drift × total`,
`shares = amount ÷ price`), and the instruction rounds shares **toward zero**, because an order is
placed for whole shares and rounding up would overshoot. Not: trading back only to the edge of the
band, which leaves the holding to cross the threshold again at the next wobble.

## The sell-list rule

A target of zero means "being sold out of". Such a holding is always on the trade list as sold in
full, whatever the threshold, and it is shown under its own *Sell list* heading rather than in its
sleeve, so it never counts toward a sleeve's figures. The page prints every share held, a fraction
included ("Sell all 12.5 shares"), never `wholeShares`: rounding toward zero is for a trade back to
a target, and would leave part of a share behind here.

## Cash and the split

`cashAfter = cash − buys + sales`. Below zero, the buys need more than the account has, which only
happens when targets pass 100%.

For the Overview's split, a holding counts by its `asset_class`, and uninvested cash counts with
bonds. `stocksToMove = target × total − stocks` is the dollars of stocks to buy (positive) or sell
across everything; the page says that each account's own targets decide *which* holdings.

## The repeated-holding list

A symbol held in more than one account is listed on the Overview (case-insensitive, a holding with
no symbol never matches). It came from the source spreadsheet's own note to itself to avoid
betting on the same thing several times.

## The one-engine and one-loader rules

`App\Portfolio\RebalanceCalculator` is the only place the arithmetic lives, query-free and
unit-tested on plain arrays. `PortfolioBook::load()` is the one loader for every page.

## What it leaves out, and why

- **Prices, daily changes and screens from a feed.** ROADMAP lists "Holdings, price or
  market-assumption feeds" as not planned: figures are typed and dated. The source spreadsheet's
  price add-on, its day-by-day change columns and its pasted stock screens are not carried over.
- **Trailing stop-loss, employee stock purchase and after-tax 401(k) calculators.** They are
  trading and payroll calculators, not rebalancing, and each would be its own tool.
- **Placing orders.** It never trades (ROADMAP: no MCP write tools that move money, ever).

`docs/retirement-rules.md`'s allocation rule chose a three-way split over holdings for the
*retirement projection*, because a workplace plan's funds often have no ticker. This tool does
not change that: it is optional, its symbol is optional, and nothing in the retirement planner
reads it.

## Data export

All three tables are in `UserDataManifest`, so the export and restore carry them whether the tool
is on or not (the module rule).
