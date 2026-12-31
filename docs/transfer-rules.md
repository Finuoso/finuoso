# Transfers

Two rows in two ledgers that are one movement of money, how loosely they are tied, and the offer
to tie a card payment a bank recorded on both sides. This covers `TransferService`,
`CardPaymentPairing`, `RefusedTransferPair` and the transfer half of the ledger's dialog
(`resources/js/ledger-transfers.js`). How a ledger row draws one is in `docs/frontend-rules.md`.

## The link rule

- **The amount is the one fact two sides share.** `transactions.transfer_id` points each row at the
  other. Date, payee, memo and cleared mark are each side's own. **Why:** a bank dates and words its
  own side, and a payment leaves checking days before it reaches the card. **Not:** rewriting both
  rows from one edit, which is what this did until 0.5.1 and which overwrote the bank's words.
- **"Transfer to Savings" is a starting name.** `create()` writes it and nothing regenerates it, so a
  rename sticks, by hand or in bulk. The one exception is moving the other side to another account
  while the name is still exactly the generated one. The row's title says which account the other side
  is in, by its current name (`Transaction::transferLabel()`), whatever the payee reads.
- **A bank record is a synced or imported row, or a hand-entered one matched to a bank row.** That
  last keeps `source = manual` and carries the bank's `external_id` (the held-review rule in
  `docs/bank-sync-rules.md`), so `Transaction::isBankRecord()` reads both. `source` alone misses it.
- **With no bank record on either side**, the amount changes on both, and *Change the date and memo on
  the other side too* starts ticked. It carries only what this edit changed (`isDirty()`), so fixing a
  memo does not undo a date the other side had already been given. Deleting removes both: it was one
  act of typing.
- **With one on either side**, the amount is locked, the other side is never written, and deleting
  removes only the side asked for. The other becomes an ordinary row. **Why:** it is a real record in
  its own ledger, and a sync would not write it again (the staging rule).
- **Unlink is on every transfer** and leaves two ordinary rows exactly as they read.
- **A linked row moves with its bank feed** (the feed-change rule in `docs/bank-sync-rules.md`),
  unless its other side is already in the ledger it would move to.

## The category side rule

- **A transfer has at most one category, and the reader never picks a side.**
  `TransferService::placeCategory()` does, so that the worksheet's signs come out right
  (`TransactionSummaryService` sums raw amounts and flips them by cash flow):

  | The two accounts | Side it goes on | Why |
  |---|---|---|
  | exactly one is Checking or Cash (`AccountType::isEveryday()`) | that one, whatever the category | a budget is kept from there. Money leaving is spent or saved, and money coming back takes away from the same line: savings brought back, or an HSA repaying a doctor bill filed under Medical. Income is the reverse, so a withdrawal returned to an IRA comes off income |
  | both, or neither | receiving for Income, paying for the rest | there is no view from checking to take, so income is what arrived and the rest is what left |
  | into Cash, under an Expense category | paying | cash drawn from savings was taken out to be spent, not put back |

  **Not:** a side per section, which is what this did first. It put every Expense on the paying side, so
  an HSA repayment counted a doctor bill twice instead of taking it off.

- **Most transfers need none, so the page does not ask.** The dialog and the row show *Add category*
  rather than a picker reading "Uncategorized", and a transfer is never counted as awaiting one
  (`scopeAwaitingCategory()`). Once one side holds it, the other draws a dash whose title says where.
- **A note where a pick is likely a mistake, and it never blocks** (`categoryNote()` in
  `ledger-transfers.js`, over `AccountType::transferKind()`). An Expense category on a payment to a
  Credit Card: its purchases already count as spending, though a card whose purchases are not tracked
  here is a fair reason. An Income category on money leaving Checking or Cash, or coming from Savings: it
  says which way income moves, in bold and the warning color so it reads as being about this pick, and
  then that money already held usually needs no category. **An IRA or other
  investment paying into checking gets none**, since that is how retirement income is recorded.
  **Not:** any wording that calls a category on a transfer unusual in itself.
- **A card's paydown is not worked out yet.** Paying $500 of which $350 is new purchases is $150 of
  paydown, and a transfer takes one category for all of it. Until 0.6 (`ROADMAP.md`) the help page says to
  leave the payment without a category and type the paydown on the worksheet.
- **A category set before 0.5.1 stays on its side** until somebody edits that transfer. Moving them in a
  migration would change figures in years already read and closed.
- **The client API is unchanged.** An app sets a transfer's category on its outgoing row only, and is
  answered with what it sent. The other side's is cleared, so there is still one.
- **Bulk categorize skips the receiving side.** A card's payments sit among its purchases, and a batch
  filing those would write into another ledger. The paying side goes through the rule above.

## The card-payment rule

One payment to a card, synced or imported from both banks, is two unrelated rows. Unlinked, it counts
as income and as spending on the dashboard's Cash Flow card, and the debt advisor cannot see it was
paid (`CardChargeObserver::paymentsBetween()` counts transfers only).

- **Offered, never applied.** `CardPaymentPairing::offers()` feeds the ledger's review dialog, in both
  accounts' ledgers: **Same payment**, **Not now**, **Never**. It needs no bank sync, and any two sources
  can pair, two typed rows included.
- **What makes a pair:** exactly opposite amounts, no more than five days apart, both unlinked and
  unsplit, onto a Credit Card account from one that is not a debt, and at least one side that reads as
  a card payment or carries the bank's own card-payment category.
- **No rival, in either direction.** Both sides reading as a payment beats one, which is what separates
  it from a grocery bill that cost the same. Two equally good matches are offered to nobody. **Why:** a
  wrong pair hides real spending, and a missed one costs nothing it did not cost before. The search runs
  over every ledger and is narrowed to one afterwards, or a rival in a third account would go unseen.
- **Its wording check is its own.** `MerchantNormalizer::paysACard()` is looser than `isCardPayment()`,
  which decides alone and withholds category suggestions. **Not:** widening that one, which would stop
  suggesting for "DISCOVER" and "CITI" rows that have no other side.
- **Linking keeps the paying side's category and clears the card's.** The same category on both is
  cleared from both: the two cancel out, and keeping one would turn a payment that counted as nothing
  into spending. A line that would clear anything says so and starts on *Not now*.
- **Never, and unlinking a payment to a card, are remembered** in `refused_transfer_pairs`, a pair of
  transactions rather than either one, and forgotten from Settings → Import Memory. Without the
  second, the page after an Unlink would offer the same two back.
- **An answer is checked again.** `apply()` works the offers out afresh and `link()` re-reads both rows
  under a lock, so a changed row or a forged pair writes nothing.
- **Left for later** (`ROADMAP.md`): linking two rows by hand, and pairing savings or loan transfers.
