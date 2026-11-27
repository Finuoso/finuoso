---
title: Using Finuoso alongside another app
summary: Keep the app that holds your records, and use Finuoso for the planning on top.
category: bringing-data-in
order: 4
related: [bringing-data-in, import-ledger-csv, import-worksheet-csv]
---

Plenty of budgeting apps are good at the part Finuoso treats as the foundation: connecting to
your bank, holding every transaction, and letting you budget month to month. What most of them
do not do is the layer above — what happens to your debts, whether your retirement plan holds
up, how much life insurance the household actually needs.

You do not have to choose. Exporting from the app you already use and importing here is
designed to be a routine rather than a migration.

## Why it does not get tedious

Three things do the work:

**The column layout is remembered.** The first file from a given source needs its columns
mapped — which column is the date, which is the amount. Finuoso saves that mapping against
the account and the file's header row, so the second file and every one after it arrives
already mapped. If the source changes its export format, the header changes with it and
Finuoso falls back to guessing rather than silently mapping the wrong columns.

**Re-importing the same period is safe.** Every transaction gets a fingerprint built from its
date, amount and payee. Import a file that overlaps one you already imported and the rows you
already have are recognized and skipped. That means you never have to be careful about
picking an exact date range — export the last ninety days every time if that is easier.

**Categories are matched by name, and the match is remembered.** When a file names a category
you do not have, you say once what it maps to and Finuoso remembers. Those mappings are
listed under Settings → Import Memory, and can be forgotten there.

## A workflow that works

1. Once a month, export from your other app. Whatever date range is easiest.
2. Import it here into the matching account.
3. Once a year — or whenever you feel like it — use **Use my ledger** on the Add Past Years
   page to roll those transactions up into the tracking worksheet.

After that, the budget report, the debt advisor and the retirement spend estimate all have
real figures underneath them, and you have not retyped anything.

## If you keep the ledger turned off

You can skip transactions entirely. Export monthly totals per category from your other app,
shape them into the worksheet's layout, and import that instead. It is less detail, and it is
enough for everything the planning tools read.

See [Importing a year of totals](/help/import-worksheet-csv).
