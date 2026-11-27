---
title: Importing a transaction file
summary: Upload a CSV of transactions into one account, map its columns once, review, import.
category: bringing-data-in
order: 1
related: [import-category-rules, import-keeping-both-apps, import-worksheet-csv]
pages: [ledger.index, import.create]
---

The ledger importer takes a CSV of individual transactions into **one account**. It is a
three-step flow — upload, map and preview, import — and nothing is written until the last
step.

## Before you start

You need the transaction ledger turned on and an account to import into.

The ledger is optional and can be switched off in **Settings → General**. If it is off, this
importer is not available — but you are not stuck: bringing across
[a year of monthly totals](/help/import-worksheet-csv) needs no ledger at all.

With it on, create an account that matches the real-world account the file came from, so its
balance means something.

## 1. Upload

Open the account, choose **Import**, and pick the file. The only hard requirement is that the
first row is column headers.

## 2. Map the columns

Finuoso guesses which column is which from the header names, and you correct it. You are
telling it:

- Which column holds the **date**.
- Which holds the **amount** — either one signed column, or a separate debit and credit pair.
- Which holds the **payee** or description.
- Optionally, which holds a **category** and which holds a **memo**.

**You only do this once per source.** The mapping is saved against the account and a
fingerprint of the file's header row, so the next file with the same headers arrives already
mapped. If the source changes its export format the headers change too, and Finuoso goes back
to guessing rather than confidently mapping the wrong columns.

Saved layouts are listed under Settings → Import Memory, and can be forgotten there.

## 3. Review the preview

Every row is shown before anything is saved. Three things are worth looking at:

**Rows already imported.** Each transaction carries a fingerprint made from its date, amount
and payee, as your bank wrote them. Anything matching a transaction you already have is flagged
as a **likely duplicate** and left unticked. The fingerprint keeps what the bank sent even after
you rename or correct the transaction in your ledger. That is what makes re-importing an
overlapping date range safe: you never have to be careful about picking exact boundaries.

A row that matches an existing transaction on amount, within a few days of it, but under a
different payee is flagged as a **possible duplicate** and also left unticked. This is usually
a transaction you entered by hand before the bank's export caught up. The preview names the
transaction it matched, so you can decide. Tick it if it really is a second charge.

**Categories.** If the file has a category column, each name is matched against your own
categories. A name that does not match is something you resolve here, once, and Finuoso
remembers it. If the file has no category column, Finuoso suggests one from the payee —
first from your own past decisions about that merchant, then from a bundled reference table.

**Anything flagged.** Rows Finuoso could not parse are marked and left out rather than
guessed at.

## 4. Import

Only the rows you left ticked are written.

## Afterwards

The transactions are in the ledger. To get them into the tracking worksheet — which is what
the budget report and the planning tools read — use **Use my ledger** on the Add Past Years
page, or click a month heading on the worksheet and choose **Fill from ledger**.
