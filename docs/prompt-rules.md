# Sign-in prompt rules

One-shot messages shown on the first page after a sign-in: `app/Prompts/`, `user_prompts`,
`App\Services\PromptInbox`, `App\Listeners\QueueSignInPrompt`, `<x-sign-in-prompt>` and
`PUT /prompts/{key}`. Off until `FINUOSO_PROMPTS_ENABLED`.

## A prompt is an occasion; guidance is a condition

The rule the framework stands on, and the test for every new scenario.

| | Speaks when | Goes away when | State |
|---|---|---|---|
| **Guidance** (`docs/guidance-framework.md`) | a condition about the user's data holds | the data changes, or the user answers and the cadence allows | worked out again from the data; `user_nudges` holds only the answer |
| **Prompt** | an *occasion* is due — a new account, a season, a release | the user answers it, once, for that occurrence | the delivery row in `user_prompts` **is** the state |

So "your 2027 budget does not exist yet" is guidance (gone the moment the budget exists), while
"planning season is here, want a guided walk through it?" is a prompt (nothing in the data says it
was handled). A prompt never appears on `/guidance`, and a guidance rule never answers to
`/prompts`. **If a scenario can be read back out of the data, it is guidance.** Not: a prompt,
which could be dismissed while still true, so the app would stop saying something still the case.

## Adding one is a class and a registry line

A class in `app/Prompts/Library/` extending `App\Prompts\Prompt`, and its key in
`PromptRegistry::TYPES`. No migration, no endpoint, no view. A prompt answers three things:

- **`occurrence(User): ?string`** is the whole of its eligibility. Null means nothing is due.
  Otherwise it names *which time* this is: `''` for a prompt that happens once in an account's
  life, a year for a seasonal one, a version for a release one. Twenty characters at most.
  `user_prompts` is unique on (user, key, occurrence), so an answer is final for one occurrence
  and the next starts clean. It is asked of every available prompt at every sign-in, so keep it
  to cheap reads.
- **`message(User): PromptMessage`** gives a title, a body, one link and the answers offered beside
  it (*Remind me later* and *Dismiss* unless it says otherwise). It is a readonly value
  object with no model in it, for `Nudge`'s reason: a later email or push channel renders the
  same message.
- **`priority()`, `requiresAccounts()`, `module()`, `remindDays()`** are optional. The registry's
  `available()` filters on `requiresAccounts()` and `module()` as every other registry does, at
  the consumer and never by removing a key, so an answer posted from a page rendered before a tool
  was switched off still resolves.

## One per sign-in, on the first page, and only then

`QueueSignInPrompt` listens for `Login` on the `web` guard and only sets a session flag. The
`sign-in-prompt` view composer *pulls* that flag. So the first full page render after a sign-in
is the only one that asks the registry anything, and it shows the single highest-priority prompt
that is due. A redirect or a JSON response never renders the layout and so never uses up the
flag. **The first-run setup spends the flag and shows nothing**, since its first screen is the
welcome. Every web sign-in path ends in `Login`: password, Google, passkey, invite acceptance, and a
remember-me cookie opening a new session. `actingAs()` and the API's bearer guard fire none,
which is why tests sign in through the form.

It is a **card in the page, not a modal**, so it can never stack on a modal a page opens by
itself (a new account's category setup). It sits above the guidance banner and is drawn apart
from it.

Its buttons drop beneath text longer than three lines (the narrow-width wrapping rule in
`docs/frontend-rules.md`).

## Three answers, and ignoring is not one of them

- **The link** (`acted`) and **Dismiss** are final for the occurrence.
- **Remind me later** sets `remind_at` (`finuoso.prompts.remind_days`). The prompt is free again
  at the first sign-in after that date.
- **Walking past it** records the showing (`shown_at`, `shown_count`) but no answer, so it
  returns at the next sign-in. That is the only moment it can return, so it cannot nag within a
  session.

`resources/js/prompts.js` removes the card optimistically for Later and Dismiss. For the link it
waits for the write before following it, because navigating away would cancel the request. It
follows the link whether the write succeeded or not. A click that opens a new tab is not held
back at all.

## Shipped prompts

- **`welcome`**: for an account younger than `finuoso.prompts.welcome_days` (14) that is not on the
  first-run setup. With no categories it says the setup is still waiting, and *Not now* is its only
  other answer, because `set-up-categories` (guidance, not dismissible) goes on saying so. With
  categories it points at Getting started. **It does not greet**: a new account lands on the setup,
  whose intro is titled "Welcome to Finuoso", and finishing the setup answers this prompt, since the
  arrival banner has already said what comes next. **Not:** a greeting card on every first page. The
  first page *is* the setup, so its button offered the setup already open, beside *Remind me later*
  and *Dismiss* on a screen with its own ways out. **Not:** holding the card until the reader leaves
  the setup, which sends them straight back. The age limit keeps an account that predates the
  feature from being treated as a newcomer.
- **`month-review`**: once the month that has just closed has tracking, offer the budget review
  walk-through for it. The occurrence is the month (`2026-10`). Reviewing writes nothing, so
  nothing in the data could say it was done: an occasion, while `track-last-month` (guidance) owns
  the untracked case. Priority 50, after `welcome`.

## The email digest: a channel, not a source

`finuoso:send-digest` (`App\Console\Commands\SendDigest`, `App\Services\DigestComposer`,
`App\Mail\DigestMail`), weekly on Mondays at 14:30 UTC, off until `FINUOSO_DIGEST_ENABLED`. It
serves guidance and prompts both, which is why it lives here and in `App\Guidance\Channel`, shared
by the two.

- **It never decides anything the app has not.** Guidance comes from the very snapshot the
  banner draws, so `guidance.enabled`, a dismissal and a snooze silence the email too. Prompts
  come from the same `occurrence()` and delivery rows as the card, so an answered or held-back
  prompt is not mailed. All the digest adds is the opt-in and a memory of what it sent.
- **Opting in is listing `Channel::Email`** in `channels()`, on a rule or a prompt. Today that is
  `track-last-month`, `plan-next-year`, `promo-ending`, `deferred-interest-deadline`,
  `debt-goal-deadline` and the `month-review` prompt: the ones about a date, where three weeks of
  silence costs something. A rule that is only true while you look (an over-budget line) is left
  to the app.
- **Only to a reader who has gone quiet**: no web sign-in for `finuoso.digest.quiet_days` (22),
  read from `users.last_sign_in_at` (`App\Listeners\StampLastSignIn`, stamped whether or not the
  digest is on). Anyone signing in already sees all of it. **Using the phone app counts too**
  (`ConnectedApps::withoutAppUseSince`), read from the tokens a phone in use is issued about every
  hour. Not: a last-seen stamp on every request, a write for what the token rows already say. An
  assistant's do not count, since it refreshes with nobody there. An account that has not signed in
  since the column existed counts by its age, so yesterday's account is not "quiet". Not
  suspended, not the honey account, and not opted out (`user_settings.digest_emails`, on
  Settings → General while the digest is on, or the mail's own unsubscribe link; matched with
  `whereDoesntHave` for the release-notes reason). An account with nothing to say gets no email. **Why 22:** the clock is
  the last sign-in, so a reader last seen on the 31st is first mailed `quiet_days` plus up to a
  week later. At 30 that lands at the next month's end, two months untracked; at 22 it lands
  inside the month that is owed. Fewer pesters a reader on a three-week rhythm. Not: a
  month-anchored run (mail on the 8th anyone not back since the 1st), which mails a habitual
  mid-month reader every month.
- **Never sooner than the app would repeat itself.** A guidance rule is mailed once per its
  cadence period, the span a dismissal holds (`user_nudges.emailed_at`): once a month for a
  monthly rule, once ever for a `Cadence::Once` one. Not: its "Not now" period, which for a monthly
  rule is a week, so every digest would repeat it. A
  prompt is mailed once per occurrence (`user_prompts.emailed_at`), and mailing it is **not an
  answer**: the card still shows at the next sign-in, because a reader who came back after the
  email should still be able to act on it there.
- **The gate off composes nothing and writes nothing**, not even the showing stamp an
  evaluation leaves, so turning it on later starts clean (the `ANNOUNCE_RELEASES` rule).
  `--dry-run` composes, to say what would go, and records nothing. The schedule entry is
  registered only while the gate is on.
- The mail carries each item's title, body and link, which can name the user's own figures. The
  privacy policy says so. Push, with the phone app, is a **third channel added with its sender**.
  Not: declaring a channel ahead of its sender, which left `Channel::Email` listed but unsent for
  two years, so its first sender had to check every rule that listed it.

## What is deliberately not here yet

A prompt can open a guided flow (`docs/wizard-rules.md`), but the next-year budget wizard
deliberately has none. "Next year has no budget" is a condition, so `plan-next-year` guidance
carries it (this doc's own test), and since that rule lists Email, the digest says it too.
