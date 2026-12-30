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
- **A transfer category**, such as To Savings, to track how much you put away. Money you bring back
  is subtracted.
- **Spending**, when the payment is the only place the cost shows up.

You pick the category once, from either account, and Finuoso works out which side it belongs on.

Be careful with spending categories on a payment to a credit card. If that card is one of your
accounts here, its purchases already count as spending, and the payment would count them again.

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
