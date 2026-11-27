---
title: Bringing data from a spreadsheet
summary: Two shapes work — a list of transactions, or a grid of monthly totals.
category: bringing-data-in
group: From another app
order: 15
related: [import-worksheet-csv, import-ledger-csv, backfill-past-years]
---

If your records are in a spreadsheet, there are two ways in and the right one depends on how
your sheet is laid out.

## If your sheet is a list of transactions

One row per transaction, with columns for the date, the amount and a description. Save it as
CSV and use the **ledger importer**, which is per account.

You will map the columns once. A category column is used if you have one; if not, Finuoso
suggests categories from the description and you confirm them on the preview.

See [Importing a transaction file](/help/import-ledger-csv).

## If your sheet is a grid of monthly totals

Category down the side, months across the top. This is the shape the **worksheet importer**
takes, and it needs no mapping step at all because the layout is fixed:

- The first column is headed `Category`.
- The next twelve are headed `Jan` through `Dec`.
- One row per category.

The easiest way to get the shape exactly right is to **export the year first** from the
tracking worksheet, open that file, and paste your figures into it. The categories are then
already named the way Finuoso expects.

See [Importing a year of totals](/help/import-worksheet-csv).

## If it is neither

Most sheets are closer to one of those two than they look. A pivot table of spend by category
and month is the second shape. A bank download you have annotated is the first.

If yours is genuinely neither — a few remembered numbers, say — use **Add Past Years**
instead, which asks for one figure per category and spreads it across the year for you.
