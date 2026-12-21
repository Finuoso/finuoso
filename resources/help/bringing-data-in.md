---
title: Bringing your data in
summary: Every way to get records into Finuoso, and which one suits what you have.
category: bringing-data-in
related: [import-keeping-both-apps, import-ledger-csv, import-worksheet-csv, backfill-past-years]
pages: [accounts.index]
---

There are four ways into Finuoso. Which one you want depends on the shape of what you have,
not on where it came from. The one exception is a whole account from another Finuoso, at the
end.

## I have a file of individual transactions

Use the **ledger importer**. It takes a CSV of transactions — date, description, amount, and
a category if the file has one — into one account. You map its columns once and Finuoso
remembers the layout for next time.

This needs the transaction ledger turned on, and an account to put them in.

See [Importing a transaction file](/help/import-ledger-csv).

## I have monthly totals per category

Use the **worksheet importer**. It takes a CSV laid out exactly like the tracking worksheet —
a `Category` column, then `Jan` through `Dec` — and fills in a year.

This is the route if you keep the ledger turned off, or if what you have is a spreadsheet of
totals rather than a list of transactions. Nothing about it needs accounts.

See [Importing a year of totals](/help/import-worksheet-csv).

## I have nothing, but I remember roughly

Use **Add Past Years**. It walks you through estimating a year from what you already track,
what you have budgeted, or simply what you remember, and then checks the result for figures
that look out of line with your other years.

An approximation is worth far more than a blank. You can type over it later.

## It is already in my ledger, I just have not tracked it

Use **Use my ledger** on the Add Past Years page. It totals a year of transactions per
category and month and writes them into the worksheet in one step.

## I have an export from another Finuoso

Use **Restore from an export**, under Settings → Your data. It takes the JSON file that page
hands out and rebuilds everything in it: budgets, tracked months, accounts and transactions,
goals, debts, retirement, insurance, giving and your settings. You see what the file holds
before anything is written.

It only goes into an empty account, so nothing already here is overwritten or mixed in. Use
it on a new account, before you set anything up. Bank connections and a linked Google
sign-in are not in the file, since it holds no credentials, so you reconnect those afterwards.

## A note on keeping your other app

None of this assumes you are leaving wherever your records live now. If your current app is
good at holding transactions and you want Finuoso for the planning on top, exporting from one
and importing into the other is a routine you can keep indefinitely.

See [Using Finuoso alongside another app](/help/import-keeping-both-apps).
