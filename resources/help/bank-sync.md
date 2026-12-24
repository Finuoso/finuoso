---
title: Connecting a bank
summary: Let a bank sync service bring your transactions in, instead of uploading files.
category: bringing-data-in
order: 2
related: [import-ledger-csv, import-category-rules]
cta: Open Accounts
cta_route: accounts.index
---

Instead of downloading a file from your bank and importing it, you can connect the bank once
and let its transactions arrive in your ledgers on their own, a few times a day. Finuoso does
this through a **bank sync service** that sits between you and your banks. Which service you
use is up to whoever runs your Finuoso server: either **SimpleFIN Bridge** or **Plaid**, and you
see only one.

Connecting is optional, and it lives on the **Accounts** page under **Bank connections**. That
card only appears when the server has bank sync turned on, and like the rest of the ledger it
needs Accounts turned on in **Settings → General**.

## Connecting

Choose **Connect a bank**. Finuoso first asks you to agree to how it uses your bank data (see
below), and then shows what to do.

**Through Plaid**, a Plaid window opens over the page. You choose your bank there and sign in to
it inside Plaid's window, never in Finuoso, and Plaid asks for your own agreement too. When it
closes, the connection appears. Each bank you connect is its own connection, so repeat this for
another bank. There is nothing to pay; whoever runs the server pays Plaid.

**Through SimpleFIN Bridge**, you need an account at the Bridge, which is a separate
service run by SimpleFIN and paid for separately (about $1.50 a month or $15 a year). You
connect your banks there, signing in to each bank on the Bridge and never in Finuoso, and then
ask the Bridge for a **setup token** for a new app. Paste that token into Finuoso. It works
only once: Finuoso trades it for its own access to your accounts, keeps that encrypted, and
never shows it again. One token covers every bank you connected at the Bridge.

The connection then lists every account the service reported. Nothing is written yet.

## Agreeing to how your bank data is used

Before a bank is connected, or reconnected after the wording has changed, Finuoso shows a short
summary: what it gets, what it is for, where it is kept, who else handles it and how to stop.
**Read the full terms** opens the complete wording beneath it. Choosing **Agree and continue**
records your agreement: which wording you agreed to, when, and the address and browser you agreed
from. Then it moves on to connecting. **Back** takes the agreement back before anything is sent.

A connection made before Finuoso asked, or one whose wording has changed since you agreed, shows
**Review and agree** on the card. That records your agreement without reconnecting. Once you have
agreed, the card shows the date.

To stop, **Disconnect** (below). That also marks your agreement as withdrawn. The record stays,
so it can still be shown which wording you agreed to and when you stopped. If you close your account,
your name, address and browser are taken off it. The privacy policy says more.

## Choosing a ledger for each account

A new connection with more than one account opens with a single form: every account the bank
reported, each with a ledger picker. A ledger with the same name is already picked; pick one for
the rest, choose **Create a new ledger for this account**, or leave an account at **Not now**.
**Save and fetch transactions** links them all and fetches the bank's transactions straight away,
so there is nothing else to press. A new ledger takes everything the bank has sent. For a ledger
you already have, each row asks how far back the bank's transactions should go, with a suggested
date picked for you, as described under **Import from** below.

Beside each reported account, pick the Finuoso ledger it should feed and choose **Save**. Once an
account feeds a ledger, the picker is put away: the row names the ledger, and **Change** brings the
picker back. Each
ledger can be fed by only one account at a time. If you have no ledger for the account yet, choose
**Create a new ledger for this account**: Finuoso makes one named after it, opened with the bank's
balance so the two agree once the transactions are written.

**Import from** is the first day whose transactions will be written. Anything the bank reports from
before that date stays out of the ledger. Finuoso picks it for you and says which date and why:

- **A ledger that a bank feed has written into before** continues where that feed left off, minus
  a few days. That way, when you move a ledger to a new connection, no days are missed in between.
  There is nothing to change here: an earlier date would repeat that feed's transactions, and a
  later one would lose days.
- **A new ledger made from the account** gets everything the bank has sent.
- **Any other ledger you already have** is looked at first, and Finuoso suggests a date from what
  is in it. If nothing in it falls within the days the bank has sent, it suggests everything the
  bank has sent, since nothing would be repeated. If it holds transactions you typed or imported
  in that time, it suggests picking up where the newest of them leaves off, minus a few days.
  Because this depends on your own history, the choices are shown straight away rather than behind
  **Change**, and each one says how many of the ledger's transactions it overlaps. Where the bank
  sends a transaction the ledger already has, it is held for you to review on **Review held
  transactions** rather than added twice — so choosing everything is safe, just more to review.

Where there is a choice, the alternatives are everything available, only new transactions from
today, or another date. Nothing older than the oldest day the bank has sent is
offered. A new connection receives as much history as the bank keeps (90 days), so that is
the limit. For an account you have never linked, Finuoso keeps only the last 90 days, so linking
one months later starts no further back than that.

Saving writes the transactions Finuoso has already received from the bank, right away. It does not
ask the bank again, so you do not have to wait for **Sync now** to become available.

## Changing an account that is already linked

Once an account feeds a ledger, changing it — pointing it at another ledger, moving its import
date, unlinking it, or picking a ledger another account already feeds (listed under **Already fed**,
with the account feeding it named under the list) — asks you to confirm first, and says what will happen:

- **The transactions it has already written stay put unless you move them.** Tick **Move** to
  carry them to the new ledger. Transfers stay behind, since a transfer belongs to two accounts,
  and so does anything the new ledger already holds or appears to hold, so nothing is counted twice.
  The dialog tells you how many of each.
- **A ledger another account feeds stops being fed by it** when you take it.
- **An earlier import date** writes what Finuoso already has from that date, without asking the bank
  again.

## Getting deleted transactions back

Deleting a transaction a bank feed wrote is permanent as far as the feed is concerned: the next sync
does not bring it back, even though the bank still reports it. If you deleted some by mistake,
choose **Not linked / Reset** for that account and **Save**. When any of its transactions have been
deleted from the ledger, the dialog says how many and offers **Reset**. After a reset they are
written again the next time you link the account, from its import date.

Only reset if you want those transactions back. If you entered them again yourself or imported them
from a file, they may appear twice: Finuoso holds back the ones it recognizes as already in the
ledger, but one with a different date or payee can slip through.

## What gets written

- **Only transactions that have posted.** A pending one waits until the bank posts it, and is
  dropped if it never does.
- **They are categorized the way an import is.** A category name the service sends is matched
  to one of yours, and your own payee rules apply. Anything Finuoso can only guess is left
  uncategorized rather than applied. See
  [Category rules and import memory](/help/import-category-rules).
- **Possible duplicates are held back.** If a transaction looks like one already in the ledger
  (the same amount within a few days, typically from a file you imported or something you typed
  in), it is not written. This is the safe failure: a duplicate in a ledger is harder to notice
  than a missing row. It waits for you instead. See the next section.
- **A transaction you delete stays deleted.** The next sync does not bring it back.

## Reviewing what was held back

When anything is waiting, the **Bank connections** card and the ledger's header both link to
**Review Held Transactions**. Each held transaction is shown beside the one in your ledger it
resembles, and you say which it is:

- **The same one.** Nothing is added. The transaction already in your ledger is kept exactly as
  you have it, and Finuoso remembers that it is this bank transaction, so it is not held again.
- **A different one.** It really is a second transaction, such as two identical coffees. It is
  written into the ledger.
- **Dismiss.** It is left out of the ledger. Dismissed transactions are kept in a **Dismissed**
  list at the foot of the same page, where **Restore** brings one back to be answered again.

If the transaction it resembled is no longer in the ledger, only the last two are offered. When a
first sync overlaps a lot of history you already imported, **Dismiss all** or **Add all** answers
for the whole ledger at once. If **Dismiss all** took a real transaction with the repeats, restore
it from the Dismissed list, or use **Restore all** for that ledger and answer them one at a time.

## Giving new transactions a category

A transaction Finuoso could not match to one of your categories is written without one. The
ledger's header says how many are waiting, as **N need a category**, and that link narrows the
ledger to just those. From there:

- Pick a category in the row's own picker, as anywhere else in the ledger.
- To give many the same category at once, choose **Select**, tick them (or everything matching
  the filter), and **Categorize**.

### Category suggestions

Where Finuoso has a guess for any of them, a banner above the ledger says how many, and
**Review suggestions** lists them one payee at a time: the payee, the category suggested, how
many transactions it covers and why it was suggested. Each line takes one answer:

- **Use** files every transaction on that line under the suggested category.
- **Not now** leaves the line alone. It is offered again next time.
- **Never** drops the suggestion and stops Finuoso suggesting that category for that payee. The
  transactions stay uncategorized. Settings → Import Memory lists what you have dismissed, and
  forgetting one there lets it be suggested again.

Nothing changes until you press **Save**. To file a payee under a different category, leave its
line on **Not now** and use the picker on its row.

Beside **Use**, a line can also offer **From now on, file any payee containing … under …**. Tick
it and Finuoso writes a payee rule, so the next transaction from that payee is categorized as it
arrives, without asking. It starts ticked only for a payee you have filed that way before. Rules
are listed, changed and removed under Settings → Import Memory: see
[Category rules and import memory](/help/import-category-rules).

## When a connection needs attention

If the service stops accepting Finuoso's access (a subscription has lapsed, say, or you revoked
it), the connection stops syncing and is marked **Needs attention**. Choose **Reconnect**. Through
Plaid, its window opens again for you to sign in to the bank; through SimpleFIN Bridge, paste a new
setup token from the Bridge. The connection keeps its ledger links and picks up where it stopped.

Sometimes one bank inside a SimpleFIN Bridge connection stops while the rest carry on, usually
because that bank wants you to sign in again. The affected account says so in its **Status**
column. That is fixed at the Bridge, by signing in to the bank there; nothing needs reconnecting
in Finuoso.

If Finuoso refuses a setup token as coming from an address it is not allowed to contact, the
server only accepts tokens from the Bridge addresses its operator has listed
(`BANK_SYNC_SIMPLEFIN_HOSTS`).

**Sync now** fetches straight away. It is limited by how often the service itself refreshes, so
right after a sync it waits a while before allowing another.

Finuoso also emails you when a connection stops, or when one has been failing for a few days, since
a ledger that has gone quiet is easy to miss. You can turn that off under **Settings → General**.

## Disconnecting

**Disconnect** stops the connection for good. Its ledgers are released and its access is
deleted from Finuoso. Transactions it already wrote stay in your ledgers; everything else it
received — held, dismissed or never linked — is deleted. Through Plaid, Finuoso also tells Plaid
to end its access. SimpleFIN Bridge offers no way for Finuoso to revoke access for you, so revoke
it on the Bridge's site as well.

## When the server changes services

If the server moves to a different bank sync service, your existing connection keeps syncing
for a while, and the card says it is being retired. Connect your bank through the new service,
then pick each ledger under its new account. The ledger moves across and starts where the old
connection stopped. Once nothing is linked to the old connection any more, it stops syncing,
and you can disconnect it.

The server may instead keep you on the service you already use while new accounts get the new one.
Your connections then carry on as before, and the card offers **Move to** the new service for when
you are ready. Moving is one way: once you move, new banks connect through the new service, and
your old connections are retired as above.

## What Finuoso never stores

No full account numbers, and not your bank sign-in. An account's name, as your bank reports it,
may include its last few digits. What it stores is the access the sync service
gave it, encrypted, plus each account's name, institution and balance as the service reports
them.
