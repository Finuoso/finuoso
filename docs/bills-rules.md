# Bills & Subscriptions

What comes round, when it is next due, and what it costs a year. This covers `App\Models\Bill`,
`App\Models\BillDate`, `app/Bills/` and `/bills`. The page and its records are built, with
suggestions and matching from the ledger; what is left is in `ROADMAP.md`'s "Bills &
Subscriptions", in the order they are to be built.

## The bill rule

**A bill is an expectation, never a transaction.** It holds an amount, a frequency, a due date, a
category and optionally an account. No balance, worksheet total, budget or report counts it, and
marking one paid writes nothing to the ledger. A payment in the ledger can answer a date (the matching
rule), never the other way round.

- **Not:** future rows in the ledger. Every balance and worksheet total counts every status, so an
  unpaid bill would read as spent, and bank sync would bring the same payment in again.
- **Not:** a list drawn from the ledger each time, which has no date to correct and nothing for a
  reader without a ledger.
- **Core, not a module, and outside `accounts-enabled`.** The budget reports will read bills, and
  nothing in the core may need a module. With Accounts off the account picker is gone, a posted
  account is refused, and a link made earlier is kept but not named.
- **A bill outlives its category and its account** (`nullOnDelete`). Deleting a category with a
  replacement chosen moves its bills there, and the confirm counts them.
- A category is required when the reader has one that takes money out, and not asked for otherwise.
- `direction` tells a bill from a paycheck. Every total asks for one or the other
  (`Bill::outgoing()`, `Bill::incoming()`), so none can mix money in with money out.

## The schedule rule

**Due dates are worked out, not stored.** `App\Bills\BillSchedule` answers any question about them
from `anchor_on` (one due date) and `frequency`. `bill_dates` holds a row only for a date somebody
answered (paid, skipped) or changed (due on another day, or for another amount, this once).

- **Always counted from the anchor, never from the date before.** A bill due on the 31st is due on
  February 28 and then on March 31. Stepping from date to date would leave it on the 28th for good.
- **`due_on` is the date on the schedule and never moves.** It is the row's identity, so a date
  moved to another day keeps it and says where it went in `moved_to`.
- **The edit form asks for the next due date, and the anchor moves only if that answer changes.**
  Otherwise renaming that bill in February would make the 28th its day. A new date or frequency goes
  through `Bill::startFrom()`, which keeps the answers given before that day and drops what is
  stored from it on, along with any unanswered change: both described the old schedule.
- **Twice a month takes two days**: the anchor's own and `second_day`, where 31 is the last day. The
  anchor is read as the last day when it is the last of its month, or a next due date of February 28
  would become the 28th for good; someone paid on the 30th gives the other day as the next date. Two
  days that a short month would pull onto one date are refused (`BillFrequency::daysCollide()`),
  because `due_on` is what names a date. **Not:** every 15 days, which is on no payslip.
- `anchor_on`, `active_from`, `paused_at` and `direction` are out of `$fillable`. Each has a method
  that keeps the rest in step.
- `BillFrequency` is not `ChargeCadence`. That one is what the ledger can recognize; this is what
  the owner says. The cases both have share their values.

## The paycheck rule

**A paycheck is a bill whose money comes in**, so it has the same schedule, answers, pausing and ending,
and still writes nothing to the ledger. Bills owns when it comes. What is inside it is `bill_lines`: gross
pay, positive, and each deduction, negative, coming to `amount`, **which is the deposit** and not the gross,
because the deposit is what the bank shows. What a deduction means to the budget is the paycheck rule in
`docs/budget-planner-rules.md`.

- **It is saved from a deposit and nowhere else.** *Break down paycheck* in the ledger's split editor offers
  *Save as my paycheck*, and `App\Bills\PaycheckRecorder` writes it in the deposit's own transaction. The
  deposit's date is the first payday, so only the frequency is asked. **Not:** an Add Paycheck form, which
  would ask for every figure on a payslip with nothing to check them against.
- ***Use my paycheck* fills the lines, and gross takes whatever differs.** Nothing is ever applied to a
  deposit without that click. Using one leaves it as it was; *Save these amounts to my paycheck* is how a
  raise reaches it, and the edit dialog on `/bills` changes only when it comes.
- **Saving a deposit from a paycheck marks the nearest payday received**, with the deposit in
  `bill_dates.transaction_id`, which is unique: one deposit answers one payday. Nearest means within five
  days, and never as far as halfway to the next. A bonus lands near none and marks none.
- **Its own card on the page, and in no total there.** Not drawn without one.
- **A deduction is never also a bill.** Insurance taken out of pay is a line; the same premium paid from
  checking is a bill.
- Deleting the deposit leaves the payday answered. Deleting a category with a replacement moves the lines.

## The bill-suggestion rule

`App\Bills\BillFinder` offers what repeats in the ledger and is not on the page. **Offered, never added.**
*Add* opens the ordinary dialog filled in, because the reader knows the real due date. A paycheck is kept
from its latest deposit instead, as one line until the reader breaks a deposit down.

- **A merchant is read across the whole ledger**, whatever its rows were filed under, and at what the bank
  took, so a split counts once and whole. **Not:** the budget line's reading, which misses a merchant filed
  under two lines or none.
- **Whether it repeats is `ChargeCadence::read()`, for this and for a budget line**, or the two would
  disagree about one merchant. The short cadences and twice a year also need the amount to hold, or every
  grocery store is a bill. Pay may move by half.
- **Every two weeks and twice a month have nearly the same gaps.** The first keeps to a weekday. The second
  keeps to two days of the month, give or take a weekend (`App\Support\TwiceAMonth`).
- **The latest price is offered, not the typical one**, unless the last three differ. One rise is a new
  price, not an amount that varies.
- **Not suggested:** card payments and transfers, anything that has stopped, money arriving on a card or
  loan, and a deposit that is interest or was filed as anything but income.
- **A bill covers its merchant**, ended ones included. `bills.merchant_key` keeps the merchant it was
  suggested from, since the name is the owner's to change. A bill typed by hand is read by its name.
- **A refusal is per merchant and frequency**, so a yearly charge refused does not silence a monthly one.
  *Not now* lasts 90 days. *Don't suggest again* is for good. Both are in Settings → Import Memory with Forget.

Two charges a month from one merchant, such as two app-store subscriptions, read as no cadence and are not
offered.

## The matching rule

**A payment in the ledger marks its due date paid, and is itself left alone.** `App\Bills\BillMatcher` runs from
`Transaction`'s saved hook, so a typed row, an import, a sync and the phone match alike. **Not:** a call in
each writer, which the next writer would forget. It is `scoped()` and remembers an owner's bills for the
request, or a two-thousand-row import would query them two thousand times.

- **Payee, day and amount must all fit.** The payee is `Bill::merchant()`: `merchant_key`, or the name. The day
  is within 7 of the due date (5 for a payday) and never as far as halfway to the next. The amount is within a
  quarter of a steady bill, which lets a price rise through and most other purchases not. A bill that varies
  may come to three times as much or a third, and pay may move by half, which a bonus is past.
- **One transaction pays one date** (`bill_dates.transaction_id` is unique). A date marked paid by hand is
  still linked when its payment arrives; one skipped is not.
- **An undone match is not made again.** The row stays as `changed` with `by_hand`, and only the reader may
  answer it. Dropping the row would let the next import make the same match.
- **Marking one paid by hand looks for the payment**: exactly one row of that amount within three days is
  linked, and its payee kept on a bill that has none. "Car insurance" is not what the bank prints. The dialog's
  *Payee in your ledger* shows it and can change it.
- **The bill's own amount never follows a payment.** A price that rose is the reader's to accept.
- **A matched payday offers *Break it down*** when the paycheck has deductions. It opens the ledger's form with
  the lines filled in and writes nothing itself.
- ***Record payment* is offered for a bill paid from an account no feed writes to**, where it would otherwise go
  in twice. The form carries the bill, so the date it was opened for is answered however early the payment is.
- Deleting the payment leaves the date paid.

`UpcomingBillsWidget` is the dashboard card: bills due within 30 days, and the next payday on a line of its own.

## The bill-item rule

**A budget item can stand for a bill, and a changed price is offered to it.** `budget_items.bill_id` is that
link. The itemize popup's *Suggest items* lists the line's bills first, at a year of each, and *Add selected*
stores the link. `App\Bills\BillBudget` answers every figure.

- **The budget never moves by itself.** When a bill comes to something else, its item says so with *Use it*,
  which types the figure into the item's own field. `/bills` names the line that still budgets the old figure
  and links to it.
- **A year is the rate, not the dates that fall in it**, so it is the page's *A year* column and a bill added in
  July is not budgeted at half.
- **A paycheck is offered line by line.** The item's category picks its lines: gross pay on the income line,
  each deduction on its own. The link is the paycheck either way.
- **A bill the line already lists by name takes that item over** instead of adding a second. A ledger charge a
  bill stands for is not offered beside it.
- **Both writers that copy a year carry the link** (`YearNavigationService`, `NextYearPlan::write()`), at the old
  figure, which the popup then offers to change.
- A year already over is never offered a new figure, and neither is a paused or ended bill. An item outlives its
  bill.
- **Not behind `accounts-enabled`.** Bills need no ledger, so the endpoint answers 404 only to a reader with
  neither.

## The bill-reminder rule

`App\Bills\BillWatch` sorts the reader's bills into **one list at most**: a reminder, a payment not seen, a
price that rose. Three guidance rules read it (`bill-reminder`, `bill-not-seen`, `bill-price-rose`), so no bill
is ever in two of them. They speak about bills the reader saved, never about a merchant the ledger repeats.

- **A reminder is asked for on the bill** (`remind_days`), and only for one that comes less often than monthly
  or is on a free trial. **Not:** every bill. Rent with a week's notice would be a card for a week of every
  month, and the dashboard's upcoming list already has it.
- **`trial` says the anchor is the day a trial ends.** `Bill::onTrial()` stops being true once that date has
  gone, and a monthly bill then has no reminder left to give.
- **No copy promises an email.** The rule is in the weekly digest, which reaches only a reader who has stopped
  signing in.
- ***Not now* lasts two days**, since a month would outlast the date. *Got it* stands until a date or a bill the
  nudge did not name.
- **"Not seen" needs three things**: the ledger has paid this bill before, the date is further gone than a
  payment may land, and the account has a newer transaction than that. Without the last, a stopped sync would
  report every bill. It never says "cancelled": another card or a new payee looks the same from here.
- **A price rise is the last payment above the bill's amount**, past `finuoso.guidance.bills`. *Use it* on the
  page and the nudge's own button both take it, and both refuse a figure that has changed since it was shown.
  A bill whose amount varies has none. The budget item then offers its new figure (the bill-item rule).
- **A date in a query is a date, never a day string.** SQLite stores `date` columns with a time, so
  `'2026-11-16 00:00:00' <= '2026-11-16'` is false and the last day falls out. Pass the Carbon.

A savings goal can take its target and date from a bill: the next-bill source in `docs/savings-goal-rules.md`.

## The past-date rule

**Answering a due date is optional, so at most one past date asks for it.** `App\Bills\BillAgenda`
is the one place the schedule and the stored rows are read together, and it answers with the latest
date that went by unanswered, the next one, and the last one answered.

- **Why:** someone who uses the page as a list would otherwise come back to a year of arrears.
- Answering a later date settles the ones before it.
- The badge says **Not marked paid** and never "late" or "overdue". All the app knows is that nobody
  answered.
- *Mark paid* acts on that date first, and on the next one when there is none.

## Pausing and ending

- **Both keep the record and its history**, and leave the bill out of the yearly total. Deleting is
  the separate act that removes them.
- **An ended bill is one with an end date and no due date left**, so a bill whose last date is paid
  early has ended, whatever day the end date says. *End* sets the end date to yesterday and drops
  any date moved to a later day, which would otherwise still be next.
- **`active_from` is the day a bill was started again.** Dates before it went by while nobody
  expected them, so none is asked about. **Not:** moving the anchor, which would lose the 31st when
  a bill is started again in February.

## What it costs a year

`Bill::annual()` is the amount times how often it comes round (a weekly bill is 52). It is a rate, so
an end date does not shorten it, and a date changed for another amount does not move it.
