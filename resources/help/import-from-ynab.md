---
title: Bringing data from YNAB
summary: Export your register as CSV, then import it into an account here.
category: bringing-data-in
group: From another app
order: 11
related: [import-ledger-csv, import-keeping-both-apps, import-worksheet-csv]
---

YNAB exports as CSV, which the ledger importer reads directly.

## What to export

You want the **transaction register**, as CSV, covering whatever period you care about.
YNAB's export typically produces a register file and a budget file — it is the register you
want here.

Finuoso can use a date, an amount, a payee, a category and a memo. YNAB splits amounts into
separate **Outflow** and **Inflow** columns, and the mapping screen recognizes those two as the
money-out and money-in pair on its own — check them there, along with the rest, before you
continue.

## One thing worth knowing about categories

YNAB category names usually carry their group with them. Finuoso keeps groups and categories
as separate things, so a name like `Immediate Obligations: Electric` will not match anything
automatically the first time.

That is a one-time cost, not an ongoing one. On the preview screen you say what each
unrecognized name maps to, and Finuoso remembers the mapping for every future import. Those
mappings live under Settings → Import Memory and can be changed or forgotten there.

## Importing it

1. Create an account here matching the YNAB account the register came from.
2. Open it, choose **Import**, upload the file.
3. Map the columns once.
4. Resolve any category names Finuoso does not recognize.
5. Review the preview and import.

## A note on method

YNAB's envelope method and Finuoso's plan-then-compare are different ways of thinking, and
this import does not try to translate one into the other. What comes across is the record of
what happened — which is what the budget report, the debt advisor and the retirement spend
estimate all read.
