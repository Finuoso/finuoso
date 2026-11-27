---
title: Category rules and import memory
summary: How Finuoso learns to categorize your imports, and how to change its mind.
category: bringing-data-in
order: 3
related: [import-ledger-csv, import-keeping-both-apps]
cta: Open Import Memory
cta_route: settings.import-mappings
pages: [settings.import-mappings]
---

Categorizing an import is the tedious part, so Finuoso tries hard to only ask you once. It
works through four sources, in order, and stops at the first that answers.

## 1. The file's own category column

If the export names a category, that name is matched against yours. An exact match is used.
A name you have mapped before is used. Anything else you resolve on the preview, and the
answer is remembered.

## 2. Your own payee rules

A rule says: *if the payee or the memo contains this text, it is this category.* They are
literal, case-insensitive and checked in order, first match wins.

You can write one from Settings → Import Memory, or — usually easier — straight from a row on
the import preview. A row nothing has claimed offers **add a rule**; a row a rule already
claimed offers **edit that rule**. Either way the preview immediately re-resolves every row
the change affected, so you can see what a rule did before committing to it.

## 3. What you have done before with this merchant

If you have categorized `TRADER JOE'S #452` as Groceries in the past, the next one is
suggested as Groceries.

## 4. A bundled reference table

Finuoso ships a table of common merchants and the kind of business each is. It is used only
when nothing above answered, and only ever as a suggestion.

## Suggestions are always suggestions

Nothing from sources 2 through 4 is ever applied silently. Every guess appears on the preview
as a pre-filled choice you can change, and you see all of them before anything is saved.

## Changing your mind

Settings → **Import Memory** lists everything Finuoso has remembered:

- **Remembered names** — a category name from a file, and what you mapped it to.
- **Remembered merchants** — a merchant label from the bundled table, and your category for it.
- **Saved file layouts** — which column was which, per account and file shape.
- **Dismissed suggestions** — a category you told Finuoso never to suggest for a payee, from a
  ledger's suggestion review.

Each can be forgotten. Forgetting a mapping does not change anything already imported; it only
means you will be asked again next time.
