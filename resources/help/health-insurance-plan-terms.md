---
title: Reading a plan's terms
summary: Deductibles, out-of-pocket maximums, copays and coinsurance — what each means and how Finuoso applies them.
category: planning-tools
order: 7
related: [health-insurance, health-insurance-care-estimate]
pages: [health-insurance.plans]
---

Every plan is entered once, from its **Summary of Benefits and Coverage** (SBC). The SBC is a
standard form, so the same rows appear in the same order for every plan, and the Plans tab
follows them.

## The deductible

What you pay in full before the plan starts sharing costs. There are two figures, one per
person and one for the family, and which applies depends on who is covered: one person uses
the per-person figure; two or more use both.

How the two interact is the detail most worth checking:

- **Embedded.** Each person's cover starts once *they* have met the per-person deductible,
  even if the family figure has not been reached. Most PPOs work this way.
- **Aggregate** (non-embedded). Nobody's cover starts until the family between them has met
  the whole family deductible. Common on HSA-eligible plans, and much more expensive for a
  family where one person needs most of the care.

The SBC usually says which in a footnote to the deductible row.

Some plans state a **third** figure: "$2,000 individual, $4,000 family, with an embedded $3,500
individual deductible for family coverage". The $2,000 applies when you are the only person on
the plan; the $3,500 is each person's own deductible once two or more are covered. HSA-eligible
plans do this because the IRS requires an embedded deductible under family coverage to be at
least the *family* minimum. Enter it as **Deductible, per person under family coverage**; leave
that blank when the plan states only two figures.

## The out-of-pocket maximum

The most you pay toward covered care in the year. Deductible, copays and coinsurance all count
toward it; premiums never do. Under family coverage the per-person maximum still applies to
each person, so one person's large year stops at their own maximum.

The **worst case** on the Overview is the year you reach it.

## What you pay for each kind of care

Each row of the benefits table says one of:

- **No charge** — the plan pays everything. In-network preventive care is free on almost every plan (an old, "grandfathered" plan can be the exception).
- **Copay** — a flat amount per visit or fill, from the first one. It counts toward the
  out-of-pocket maximum but not the deductible.
- **Coinsurance** — a percentage of the bill, from the first one.
- **Deductible, then copay** — you pay the full bill until the deductible is met, then the
  copay. Common for prescriptions on HSA-eligible plans.
- **Deductible, then coinsurance** — you pay the full bill until the deductible is met, then
  the percentage. Leave the percentage blank to use the plan's own rate.
- **Not covered** — you pay everything, and it never counts toward the maximum.

## Out of network

The out-of-network figures are kept with the plan so its terms are complete, but the estimate
assumes in-network care. Out-of-network bills can also exceed the plan's allowed amount
("balance billing"), which no plan caps.

## The warnings under a plan

For an HSA-eligible plan, Finuoso checks the deductible and out-of-pocket maximum against the
IRS's figures for the plan year. A warning means something looks off and is worth checking
against the plan document. It never stops a save, because the plan document is the authority.
