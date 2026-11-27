---
title: Bringing data from Monarch Money
summary: Export transactions as CSV, then import them into an account here.
category: bringing-data-in
group: From another app
order: 10
related: [import-ledger-csv, import-keeping-both-apps, import-worksheet-csv]
---

Monarch Money exports transactions as CSV, which is the format Finuoso's ledger importer
reads. There is nothing to install and no connection to set up.

## What to export

In Monarch, find the transactions export. You want:

- **A CSV of transactions**, not a summary or a report.
- **A date range** that covers what you want here. It does not have to line up neatly with
  anything — overlapping an import you have already done is safe, because Finuoso recognizes
  transactions it already holds.
- **All the columns it offers.** Extra columns cost nothing; a missing one is the only thing
  that causes trouble.

The columns Finuoso can use are a date, an amount, a description or payee, and — if the
export has one — a category. A memo or notes column can be mapped too.

## What the file needs to contain

Rather than matching a particular header row, Finuoso asks you which column is which the
first time it sees a file from a given source, and then remembers. So the only things that
genuinely matter are:

- The **first row is column headers**.
- There is **one row per transaction**.
- Amounts are numbers. Either convention works — money out as a negative, or separate debit
  and credit columns — and you say which on the mapping screen.

## Importing it

1. Turn on the transaction ledger if you have not (Settings → General) and create an account
   to match the one the export came from.
2. Open that account, choose **Import**, and upload the file.
3. Map the columns. This is the only time you will do this for this source.
4. Review the preview. Every row is shown before anything is saved, with anything Finuoso is
   unsure about flagged.
5. Import.

The next Monarch export you upload into the same account arrives already mapped.

## If you would rather not keep a ledger

You can skip transactions entirely and bring across monthly category totals instead. See
[Importing a year of totals](/help/import-worksheet-csv).
