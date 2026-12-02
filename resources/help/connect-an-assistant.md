---
title: Connecting an AI assistant
summary: Let an assistant such as Claude read your Finuoso figures, and what it can and cannot see.
category: reference
order: 20
related: [guidance-suggestions, budget-report, debt-advisor, retirement]
cta: Open Security settings
cta_route: settings.security
pages: [settings.security]
---

If your Finuoso has it turned on, an AI assistant that supports **remote MCP servers** (the
Model Context Protocol) can read your figures and answer questions with them: "where am I over
budget this year?", "what if I paid $800 a month on my debts?", "does my retirement money
last?". The assistant asks Finuoso's own calculations rather than working the numbers out
itself, so its answers agree with what you see here.

## Connecting

**Settings → Security** shows the address to add when this is available. In your assistant,
look for a setting to add a *custom connector* or an *MCP server*, and paste the address there.
The assistant sends you to Finuoso to sign in, and Finuoso shows what it is asking to see
before anything is shared. You are asked every time an assistant signs in.

## What it can see

The sign-in screen lists everything the assistant is asking to see, and you allow it or not.
The areas are:

- your dashboard figures and suggested next steps, with the follow-ups from plans you applied;
- your budgets and the budget reports;
- your savings goals;
- your debts and how they pay off, what your budget could put toward them, and a balance
  transfer or consolidation loan you ask it to weigh;
- your retirement outlook;
- your life and health insurance figures, and your giving plan, if you use those tools;
- your accounts and their transactions, through a search that returns at most 50 at a time.

Anything the assistant did not ask for, or you did not allow, is not offered to it at all, and
neither is a tool you have turned off in **Settings → Tools**. If Finuoso later adds an area,
an assistant you connected before sees it only after you disconnect and connect it again.

## Guided sessions

Some assistants also list a few ready-made sessions from Finuoso that you can start yourself:
a **monthly review** of one tracked month, **planning next year's budget** from the budget
reports, and a **debt check-in**, optionally weighing a monthly amount you name. Each one only
asks the assistant to read Finuoso's figures in a sensible order; it adds nothing of its own. A
session appears only if the assistant was allowed to see the areas it reads. Planning next
year's budget saves nothing: it ends by pointing you to Finuoso's own planner, where you make
the budget.

## What it cannot do

It can only read. It cannot add, change or delete anything in Finuoso, and it cannot move money.
When it asks "what if" (a different monthly debt payment, a different retirement contribution),
Finuoso works the answer out and saves nothing.

The figures are calculations from what you entered and the assumptions you set. They are not
financial advice, whoever is reading them out to you.

## Disconnecting

Every connected assistant is listed under **Connected apps and devices** on the Security tab.
**Disconnect** ends its access at once; to come back, it has to sign in again and you have to
approve it again. Finuoso also disconnects an assistant on its own if it keeps sending requests
too fast.
