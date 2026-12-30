---
title: Transfers and card payments
summary: How the two sides of a transfer are tied together, when one needs a category, and how to link a card payment.
category: bringing-data-in
order: 4
related: [bank-sync, import-ledger-csv, tracking-worksheet]
---

A transfer is money moving between two of your own accounts. Finuoso keeps it as two
transactions, one in each account, and links them so it is not mistaken for income or
spending.

## Adding one

Choose **Add Transaction** in either account, tick **Transfer**, and pick the other account.
Finuoso names both sides "Transfer to" or "Transfer from". That is only a starting name, so
change it to whatever you like. Hold the pointer over the ⇆ on a row to see which account the
other side is in.

## Changing or deleting one

The two sides share an amount. Each keeps its own date, name, memo and cleared mark, because
your two banks rarely agree on those.

- **If you typed both sides,** changing the amount changes both. The date and memo follow too,
  unless you untick **Change the date and memo on the other side too**. Deleting one deletes both.
- **If either side came from your bank or a file,** the amount is locked, and deleting one side
  leaves the other where it is.

**Unlink**, in the Edit dialog, takes the link away and leaves two ordinary transactions.

## Whether a transfer needs a category

Most do not. Moving money to savings or paying off a card is neither income nor spending. Choose
**Add category** when you want one counted in your budget:

- **Income**, for money that is new to you, such as a withdrawal from an IRA.
- **A transfer category**, such as To Savings or To Retirement, to track how much you put away.
- **Spending**, when the payment is the only place the cost shows up, such as a car loan.

You pick the category once, from either account. It counts the way it looks from your Checking or
Cash account: money leaving adds to what you spent or saved, and money coming back takes away from it.
So when a health savings account pays you back for a doctor bill, file that transfer under the same
category as the bill, and the two cancel out.

Money you put into an IRA can be a transfer or spending, and what is left over is the same either way.
A transfer category is usually the better fit: as spending, it lowers your savings rate and
makes the estimate of what retirement will cost too high.

### Paying a credit card

If the card is one of your accounts here, its purchases already count as spending, so most payments
need no category. A spending category would count those purchases again.

If you are paying off a balance you carried, only part of the payment is paydown. Say you pay $500 and
$350 of that is this month's purchases: the other $150 is paydown. To track it, leave the payment
without a category and type the $150 on that line of your
[tracking worksheet](/help/tracking-worksheet).

A paydown line is usually **spending**, because it uses this year's income, and a debt can only be
linked to a spending line. If you think of paying down debt as a kind of saving, a **transfer** line
keeps it out of your savings rate instead.

## Linking a card payment

When your bank and your card are both in Finuoso, one payment arrives twice: money leaving
checking, and money arriving on the card. When Finuoso finds two that match, a banner on either
account's page offers to link them. The amounts must be the same, the dates within five days, and
nothing else may match equally well.

- **Same payment** links the two as a transfer.
- **Not now** asks again next time.
- **Never** stops offering those two.

If linking would clear a category, the line says which one, and waits for you to choose.

If you linked two by mistake, use **Unlink**. Finuoso will not offer that pair again unless you
forget it under [Settings → Import Memory](/settings/import-mappings).
