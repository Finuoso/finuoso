---
title: Importing a year of totals
summary: A fixed CSV layout — Category, then Jan through Dec — that fills in a whole year.
category: bringing-data-in
order: 2
related: [import-ledger-csv, backfill-past-years, tracking-worksheet]
pages: [tracking.import.create]
---

The worksheet importer takes monthly totals per category and fills in a year of the tracking
worksheet. It needs no accounts and no transaction ledger, which makes it the main route in
if you keep the ledger turned off.

## The layout

Fixed, so there is no mapping step:

| Category | Jan | Feb | … | Dec |
|---|---|---|---|---|
| Groceries | 612.40 | 588.10 | … | 640.00 |
| Rent/Mortgage | 1850 | 1850 | … | 1850 |

- First column headed `Category`, then twelve columns headed `Jan` through `Dec`, in order.
- One row per category.
- The first row is the headers.

**The easiest way to get this exactly right is to export the year first.** Open the tracking
worksheet for the year you want, choose **Export**, and edit the file that comes back. Your
categories are then already named the way Finuoso expects them.

## Blank cells are left alone

Only the months your file actually fills in are written. A file covering January to June
cannot wipe out July to December, and a row you delete from the file is simply not touched.

An explicit `0` is different from a blank — it is stored as zero.

## Which way the signs go

Some exports write money out as a negative number and some write it as a positive. Finuoso
works out which convention your file uses by looking at the whole file, and tells you on the
preview which way it read it. If it guessed wrong you can flip it there, without re-uploading.

## Categories are matched by name

A name in the file that matches one of your categories is used. A name that does not is
something you resolve on the preview — and unlike the ledger importer, an unresolved name
here is an **error rather than a guess**. The file is a grid of totals with no payee to reason
from, so there is nothing to guess with, and quietly dropping a row would lose a month of
spending without saying so.

Mappings you make here are remembered, and are listed under Settings → Import Memory.

## Steps

1. Open the tracking worksheet for the year, or go to **Add Past Years** and choose
   **Upload CSV** for the year you want.
2. Upload the file.
3. Check the preview — the sign convention, the category matches, and which cells will be
   written.
4. Import.
