# Sample wording for your Fees section

The Fees section of `/terms` is your agreement with the people who use your install. If using it
costs nothing, set `FINUOSO_TERMS_FEES=free` and you need no file. For anything else, write your own
`fees.md`. These are starting points, not legal advice: change them until each sentence is true of
your install, and replace everything in [brackets].

Copy one into a file named `fees.md`, in the directory `FINUOSO_LEGAL_PATH` names.
`.env.selfhost.example` shows how to mount it. Keep the `updated:` block at the top, with the date you
last changed the wording. Leave out the heading, because the page prints it.

The terms promise your users that a change to what they may owe is announced, so tell them when you
change this file.

## Shared costs

```markdown
---
updated: 2027-01-31
---
The people who use this instance share what it costs to run, about [amount] a [month]. Contributing
is voluntary, and your account works the same whether you do or not.
```

## Free now, paid later

```markdown
---
updated: 2027-01-31
---
This instance is free to use today. **A fee will be required later, for every account, including one
opened while it was free.** You will be told by email at least [60] days before it begins, and nothing
will be charged without your agreement. If you decide not to pay, you can export your data and close
your account.
```

## Paid

Finuoso takes no payments itself, so say how you collect them.

```markdown
---
updated: 2027-01-31
---
An account costs [price] a [month], paid by [method]. You can stop at any time by [how]. If you stop
paying, [what happens to the account], and you can still export your data. You will be told by email
at least [60] days before the price changes.
```
