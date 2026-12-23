---
updated: 2026-12-23
---
# Privacy policy

Finuoso holds a complete picture of your finances. This page says plainly what
it keeps, who else can see it, and how to get it all back or have it deleted.

{{operator}}

## What is kept

**What you type in.** Budgets, tracked months, accounts and transactions, savings
goals, debts, your retirement plan, your life-insurance scenarios and your
health-insurance comparisons. All of it is entered by you or imported by you from a
file you chose.

A health-insurance comparison holds the names you give the people it covers and the
care you expect each of them to need — visits, prescriptions, procedures, and any
what-if events you describe, such as a pregnancy or a surgery. That is
health information about your household. It is treated exactly as everything else
on this page is — who can see it, how long it is kept and how to take it with you or
have it deleted all apply to it unchanged — and no administrator view reads it.

**Your situation, if you give it.** Your birth date, whether you have a partner, the
years your children were born, how you work and are paid, and how you file your taxes and
at what rates. All of it is optional. It is used to fit the tools and suggestions to you,
and for nothing else.

**Your account.** A name, an email address, and — depending on how you sign in — a
password hash, a two-factor secret, registered passkeys, and the identifier your
Google account is known by. Passwords are hashed and never stored in a readable
form.

**Bank connections, if you make one.** Connecting a bank is optional and off unless
you choose it. When you do, Finuoso keeps:

- the **access credential** the bank connection service issues — a SimpleFIN Bridge
  access link or a Plaid access token, depending on which service this server uses —
  encrypted (see "Who can read a bank credential" below);
- the **accounts** the service reports, under the names your bank gives them, with
  their balances;
- the **transactions** the service sends, including ones you chose not to write
  into a ledger, so that a transaction you deleted is not brought back by the next
  sync. For a bank account you have never linked to a ledger, only the last 90
  days are kept. When you disconnect, every transaction that was never written
  into a ledger is deleted.

Finuoso asks the service for balances and transactions and nothing else.

**A record of sign-ins.** The date, the outcome, and the IP address of each
attempt, kept so that an attack on your account can be noticed. Active sessions
record an IP address and a browser description so you can recognize and end them.
The time of your last sign-in is kept on your account, so that the digest email,
where this server sends one, reaches only someone who has not signed in for several
weeks, and no more than once a week. It can be turned off under Settings → General,
and it carries the same suggestions the app would show you, which can name figures
from your budget.

**Request logs.** Like any web server, this one records each request it answers:
the address it came from, the page asked for, the time, and the description your
browser gives of itself. The operator reads them to keep the service running and to
block attacks, and they are deleted on a rolling basis.

**No analytics or tracking.** There are no analytics, no advertising and no
tracking pixels, and the request logs are not used to measure which pages you visit. No
third-party script runs anywhere in Finuoso.

## What is deliberately not kept

**Bank account numbers.** Finuoso offers no field for one anywhere and stores
none. An account is identified by a name you choose. A bank connection does not
change that: Finuoso does not read an account number from the service it connects
through. Two things it does keep can still carry part of one, exactly as the bank
sent them: the name your bank gives an account, which sometimes ends in its last
few digits, and a transaction's description, which can include part of an account
number on a transfer, or the name, phone number or email address of the person on
the other side of a payment. The same holds for anything in a file you import.

**Your bank password.** Finuoso never asks for it and has no way to use it. A bank
connection is brokered by a third-party service: you sign in to your bank on that
service's own site, or in its own window inside this page, which Finuoso cannot
read. Finuoso receives only the access credential described above.

## Cookies and browser storage

This site sets up to three cookies of its own, and none of them follows you anywhere
else:

- a **session cookie**, which keeps you signed in for the length of a session;
- a **security cookie**, which stops another site from submitting a form here in
  your name, for the same length of time;
- a **remember-me cookie**, set only if you tick "Remember me".

Your appearance and display preferences are stored on your account, so that they
follow you between devices. A few things that describe the screen in front of you
rather than you are kept in your browser's own storage instead: a copy of your color
mode, so a page does not flash the wrong colors while it loads; how far a grid is
zoomed; and which part of a report you were last reading. Two short-lived notes,
such as which help page a pop-out window was showing, last only until you close the
tab. None of it is sent anywhere.

## Who else can see it

Finuoso does not sell, rent or share your data, and there is no advertising of any
kind. Three services are involved in running it, and each sees only what it needs
to do its job:

- **The hosting provider**, which runs the server the application and its database
  sit on.
- **The email provider**, which delivers invitations, password resets and
  notifications. It sees the address a message is sent to and the message itself.
- **The offsite backup store**, which holds nightly database backups. Those
  backups are encrypted before they leave the server, so the storage provider
  has no access to the data within.

If you connect a bank, a fourth is involved: **the bank connection service** this
server uses — SimpleFIN Bridge or Plaid. It is what fetches your data from your bank,
and it is how Finuoso receives that data. It learns that this site is reading it, and
nothing you have entered into Finuoso.

If this server uses Plaid, you choose your bank and accounts in Plaid's own window,
and Plaid collects your data from your bank under its End User Privacy Policy
(at plaid.com/legal), which says what Plaid keeps and how it uses it. Finuoso asks
Plaid for your accounts' names, balances and transactions, and nothing else. Before
you connect, Finuoso shows you what it will receive and asks you to agree, and it
keeps a record of that agreement.

If you connect an AI assistant, the company that runs it receives whatever it reads
from your account. See "AI assistants, if you connect one" below.

**Feedback you send.** The feedback form emails your message to the operator,
together with your account's name and email address, another name and address you
give, or neither if you send it anonymously. The email provider delivers it, and it
is not stored in Finuoso.

If you sign in with Google, Google knows you signed in to this site. Finuoso
receives your email address, your name and an identifier; it receives nothing else
from your Google account and can do nothing else with it.

There is no administrator view that reads another person's financial records. The
operator of this instance has access to the server itself, which is the ordinary
position for any self-hosted or small-scale service, and is stated here rather
than implied.

**Who can read a bank credential.** A bank connection's access credential is stored
encrypted with the server's application key. That protects it in a stolen backup or
a copied database, but the application has to decrypt it to sync, so whoever holds
that key — the operator of this instance — can decrypt it too. Decrypted, a
credential is read access to the accounts behind it: their balances and
transactions, as the service reports them. With SimpleFIN Bridge that is every bank
connected to your Bridge account, not only the ones you link to a ledger. With
Plaid it is the accounts you chose in Plaid's window, and nothing else. It does
not let anyone move money or sign in to your bank. To end it at any time,
**Disconnect** the connection on the Accounts page — Finuoso deletes the
credential. With SimpleFIN Bridge, also revoke Finuoso's access on the Bridge's site,
which cannot be done from here. With Plaid, Disconnect also asks Plaid to end the
connection, so nothing more is needed there.

## AI assistants, if you connect one

Where this server offers it, you can connect an AI assistant to your account, so
that it can answer your questions with your Finuoso figures. That may be an assistant
a company runs for you, such as Claude or ChatGPT, or one you run on your own
computer. Nothing is shared with an assistant unless you connect one.

**What it can see.** When an assistant connects, Finuoso shows you a sign-in screen
listing the areas it is asking to see, such as your budgets, your debts, or your
accounts and their transactions, and it reaches only the areas you allow there. The
connection is read-only: an assistant cannot add, change or delete anything in
Finuoso, and it cannot move money.

**Where it goes.** What the assistant reads is sent to it, and so to the company that
runs it. From there it is handled under that company's own terms and privacy policy,
not this one: whether it keeps your figures, for how long, and what it uses them for
are that company's to say, and Finuoso can neither see nor change what happens to
them after that. An assistant running entirely on your own computer sends what it
reads nowhere else.

**What this server keeps about it.** The assistant's registration, under the name it
gave itself; the access you granted it; and its sign-in tokens, with the time it last
checked in. Those are what Settings → Security lists under **Connected apps and
devices**. Connecting is also recorded in the sign-in log, like any other sign-in.

**Ending it.** Disconnect the assistant under Settings → Security → **Connected apps
and devices**. Its access ends at once, and it can only come back by signing in again
with your approval. Finuoso may also disconnect an assistant on its own if it keeps
sending requests too fast. Disconnecting stops anything more being sent; what the
assistant's company has already received stays under its terms, so ask that company
if you want it removed.

## How long it is kept

Your records are kept until you delete them or close your account. Disconnecting a
bank deletes its access credential at once; the accounts and transactions it
already sent are kept, like everything else you hold here, until you delete them or
close your account. Disconnecting an AI assistant ends its access at once, and its
tokens and registration are deleted automatically within a few days. Sign-in logs
are kept for about 90 days, and request logs are deleted on a rolling basis.
Encrypted backups are kept on a rolling schedule and
age out; a deleted account's data disappears from backups as those rotate.

## Getting it back, or having it removed

Both are self-service, under **Settings → Your data**:

- **Export** everything as a set of spreadsheets or as a single JSON file. Nothing
  is summarised or left out, with one exception: a bank connection's access
  credential, which is a working key to your bank data and does not belong in a file
  that gets emailed or left in a downloads folder.
- **Delete your account**, which removes every record listed above permanently,
  bank connections included.

Three things outlive a deleted account, and none describes what you did with it.
Entries in the sign-in security log remain: that log exists to notice attacks, and
a record that anyone could erase on request would not serve its purpose. An
invitation you sent to somebody who accepted it remains as their record of how
their account began — your name comes off it. And if you connected a bank, the
record that you agreed to how Finuoso uses bank data remains, so the bank connection
service can still be shown that agreement: which wording you agreed to, when, and when
you stopped. Your account comes off it, and so do the address and browser you agreed from.

## Keeping it safe

Traffic is encrypted in transit. Backups are encrypted at rest with a key held off
the server. Sign-in attempts are rate-limited and repeated failures are blocked and
alerted on. Two-factor authentication and passkeys are both available and are worth
turning on.

No service can promise it will never be breached. What this one can say is that a
stolen backup is not a readable one, that it never asks for your bank password or
an account number and stores neither as such, and that a bank connection can be
ended from the Accounts page whenever you like.

## Getting in touch

{{support}}

## Changes

If this policy changes in a way that affects what is kept or who can see it, the
change will be described in the release notes rather than made quietly, and the date
at the foot of this page will change with it.
