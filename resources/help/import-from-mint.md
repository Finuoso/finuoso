---
title: Bringing data from Mint
summary: If you kept a Mint export, it imports like any other transaction CSV.
category: bringing-data-in
group: From another app
order: 14
related: [import-ledger-csv, import-keeping-both-apps, import-worksheet-csv]
---

Mint was shut down in 2024, so this is about a file you already have rather than an export
you are about to make. If you downloaded your transactions before it closed, or pulled them
out of the Credit Karma successor, that file imports like any other transaction CSV.

## What the file needs

- The **first row is column headers**.
- **One row per transaction**.
- A date, an amount and a description. A category column, if present, is used.

Mint's export conventions varied over the years it ran, so Finuoso does not assume any
particular layout. You map the columns once on the import screen, and it is remembered.

## Importing it

1. Create an account here to hold them.
2. Open it, choose **Import**, and upload the file.
3. Map the columns and review the preview.

## If the file spans several accounts

Mint's export usually carries every account in one file with an account-name column. Either
split it in a spreadsheet and import each part into its own account here, or import the whole
thing into one account if you only care about the categorized spending.

## If it is more than a few thousand rows

Very large files are better split by year. That also makes it easier to check that a year
came across correctly before moving on to the next one.
