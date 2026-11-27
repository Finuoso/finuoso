---
title: Bringing data from Copilot
summary: Export transactions as CSV, then import them into an account here.
category: bringing-data-in
group: From another app
order: 12
related: [import-ledger-csv, import-keeping-both-apps, import-worksheet-csv]
---

Copilot exports transactions as CSV, which is what Finuoso's ledger importer reads.

## What to export

Look for a transactions export in Copilot's settings or on the transactions screen. You want
a **CSV of individual transactions** over whatever date range suits you — overlapping a
previous import is safe, so there is no need to be precise about the boundaries.

Finuoso can use a date, an amount, a description or merchant, a category, and a note.

## Importing it

1. Create an account here to match the one the export came from, if you have not already.
2. Open the account, choose **Import**, and upload the file.
3. Map the columns the first time. Finuoso remembers the layout against the account and the
   file's header row, so subsequent exports from Copilot arrive mapped.
4. Review the preview, then import.

## If the export has no category column

That is a common case and it is handled. Finuoso guesses a category from the payee — first
from your own past decisions about that merchant, then from a bundled reference table of
common merchants. Every guess is a suggestion shown on the preview, never something applied
silently, and you can turn any of them into a standing rule from the preview itself.

See [Category rules and import memory](/help/import-category-rules).
