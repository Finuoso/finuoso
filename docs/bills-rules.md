# Bills & Subscriptions

What comes round, when it is next due, and what it costs a year. This covers `App\Models\Bill`,
`App\Models\BillDate`, `app/Bills/` and `/bills`. The page and its records are built; suggestions
from the ledger, matching, the budget link and the budget by month are in `ROADMAP.md`'s "Bills &
Subscriptions", in the order they are to be built.

## The bill rule

**A bill is an expectation, never a transaction.** It holds an amount, a frequency, a due date, a
category and optionally an account. No balance, worksheet total, budget or report counts it, and
marking one paid writes nothing to the ledger.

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
- `direction` is there so paychecks need no migration later. Nothing sets it to `in` yet, and every
  reader asks through `Bill::outgoing()`.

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
- `anchor_on`, `active_from`, `paused_at` and `direction` are out of `$fillable`. Each has a method
  that keeps the rest in step.
- `BillFrequency` is not `ChargeCadence`. That one is what the ledger can recognize; this is what
  the owner says. The cases both have share their values.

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
