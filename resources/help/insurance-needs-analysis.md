---
title: The needs analysis
summary: Five kinds of line item, and how they combine into a need for each year.
category: planning-tools
order: 4
related: [insurance-kind-cost-at-death, insurance-kind-liability, insurance-kind-ongoing-cost, insurance-kind-asset, insurance-kind-alternate-income, life-insurance]
pages: [life-insurance.needs, insurance.wizard.start]
---

The needs analysis is a grid: one row per thing that matters, one column per year of the
horizon. For each year it works out what a payout would have to cover if the death happened
that year.

## The arithmetic

For any given year:

> **what is needed** = costs at death + liabilities + every future year's ongoing costs
> − assets on hand − every future year's alternate income

and never less than zero.

## Today's value, not future dollars

A payout arrives once, at the death, and earns while your family draws on it. So a cost ten
years later needs less than its full amount set aside today. Every **ongoing cost** and every
year of **alternate income** is discounted by the scenario's **return on the payout** (4% a year
unless you change it on the scenario), and the need is what the payout must be when it is paid.

Costs at death, liabilities and assets are one amount in the year of death, so they are never
discounted.

The Overview shows the undiscounted total beside the need, labeled **in future dollars**: the
same years simply added up. The grid has it as its own row too.

That is the whole model. Everything else is detail about how each row's own figure is worked
out.

## The five kinds

Each row is one of five kinds, and the kind decides two independent things: whether the row
**adds to or reduces** the need, and whether it counts **once in the year of death** or **for
that year and every year after it**.

| Kind | Effect | Counted |
|---|---|---|
| [Cost at death](/help/insurance-kind-cost-at-death) | Adds | Year of death only |
| [Liability](/help/insurance-kind-liability) | Adds | Year of death only |
| [Ongoing cost](/help/insurance-kind-ongoing-cost) | Adds | That year and every year after |
| [Asset](/help/insurance-kind-asset) | Reduces | Year of death only |
| [Alternate income](/help/insurance-kind-alternate-income) | Reduces | That year and every year after |

The "and every year after" rows are why the need usually falls over time: the further out the
death, the fewer years of childcare or lost income are left to pay for.

## Where a row's figure comes from

Four sources, in order of precedence:

1. **A figure you typed into that year's cell.** Always wins.
2. **A link.** Some rows can follow something else in the app — a debt's payoff schedule, a
   ledger account's balance, your projected retirement total. Those move on their own.
3. **A starting figure grown forward.** An amount in the first year plus an annual growth
   rate, compounding.
4. **Nothing**, if a year window puts the row outside its range.

Growth compounds from the previous *resolved* value, so typing over one year re-bases every
year after it.

## Year windows

A row can be confined to a range of years — tuition for four years, a mortgage until it is
paid. Outside that range the grid shows a dash rather than a zero, and the window beats even a
figure you typed.

## Getting started

A blank grid is hard to start from, so there is a **guided setup** that walks through the five
kinds one at a time and offers rows built from what Finuoso already knows about you — your
debts, your accounts, your budget, your retirement savings.

You can run it on an empty scenario or add to one you have already built.
