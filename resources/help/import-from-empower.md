---
title: Bringing data from Empower
summary: Export transactions as CSV, then import them into an account here.
category: bringing-data-in
group: From another app
order: 13
related: [import-ledger-csv, import-keeping-both-apps, import-worksheet-csv]
---

Empower (formerly Personal Capital) exports transactions as CSV, which the ledger importer
reads.

## What to export

From the transactions view, look for a CSV download. You want **individual transactions**
over a date range, not a net-worth or portfolio summary.

Finuoso can use a date, an amount, a description, a category, and the account name if the
export carries one.

## If the export covers several accounts at once

Empower's export often spans every linked account in one file. Finuoso imports into **one**
account at a time, so you have two options:

- Split the file by account first, in a spreadsheet, and import each part into its matching
  account here. This is the accurate option.
- Import the whole file into one account, if you only care about the categorized spending and
  not about per-account balances. The planning tools read categories and amounts; per-account
  balances only matter if you are linking an account to a savings goal or an insurance line.

## Importing it

1. Create the account (or accounts) here.
2. Open one, choose **Import**, upload the file.
3. Map the columns once — remembered for next time.
4. Review the preview, then import.

## Investment accounts

Empower is strong on investments, and those balances are not what the ledger is for. If what
you want is your retirement projection, enter those accounts under **Retirement → Accounts**
instead, where a balance and a monthly contribution is all that is needed.
