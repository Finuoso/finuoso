# Sign-in prompt rules

One-shot messages shown on the first page after a sign-in: `app/Prompts/`, `user_prompts`,
`App\Services\PromptInbox`, `App\Listeners\QueueSignInPrompt`, `<x-sign-in-prompt>` and
`PUT /prompts/{key}`. Built 2026-11-28 for 0.4, off until `FINUOSO_PROMPTS_ENABLED`. Read this
before adding a prompt, and before deciding whether something is a prompt or a guidance rule.

## A prompt is an occasion; guidance is a condition

This is the rule the whole framework stands on, and the test to apply to every new scenario.

| | Speaks when | Goes away when | State |
|---|---|---|---|
| **Guidance** (`docs/guidance-framework.md`) | a condition about the user's data holds | the data changes, or the user answers and the cadence allows | worked out again from the data; `user_nudges` holds only the answer |
| **Prompt** | an *occasion* is due — a new account, a season, a release | the user answers it, once, for that occurrence | the delivery row in `user_prompts` **is** the state |

So "your 2027 budget does not exist yet" is guidance (true until the budget exists, and gone the
moment it does), while "planning season is here, want a guided walk through it?" is a prompt
(nothing in the data says it has been handled). A prompt never appears on `/guidance`, and a
guidance rule never answers to `/prompts`. If a scenario can be read back out of the data, it is
guidance. Building it as a prompt would let it be dismissed while still true, and the app would
then stop saying something that is still the case.

## Adding one is a class and a registry line

A class in `app/Prompts/Library/` extending `App\Prompts\Prompt`, and its key in
`PromptRegistry::TYPES`. No migration, no endpoint, no view. A prompt answers three things:

- **`occurrence(User): ?string`** is the whole of its eligibility. Null means nothing is due.
  Otherwise it names *which time* this is: `''` for a prompt that happens once in an account's
  life, a year for a seasonal one, a version for a release one. Twenty characters at most.
  `user_prompts` is unique on (user, key, occurrence), so an answer is final for one occurrence
  and the next one starts clean, which is how something annual stays one-shot.
  It is asked of every available prompt at every sign-in, so keep it to cheap reads.
- **`message(User): PromptMessage`** gives a title, a body and one link. It is a readonly value
  object with no model in it, for `Nudge`'s reason: a later email or push channel renders the
  same message.
- **`priority()`, `requiresAccounts()`, `module()`, `remindDays()`** are optional. The registry's
  `available()` filters on the last three's siblings exactly as every other registry does. It
  filters at the consumer and never removes a key, so an answer posted from a page rendered
  before a tool was switched off still resolves.

## One per sign-in, on the first page, and only then

`QueueSignInPrompt` listens for `Login` on the `web` guard and only sets a session flag. The
`sign-in-prompt` view composer *pulls* that flag. So the first full page render after a sign-in
is the only one that asks the registry anything, and it shows the single highest-priority prompt
that is due. A redirect or a JSON response never renders the layout and so never uses up the
flag. Every web sign-in path ends in `Login`: password, Google, passkey, invite acceptance, and a
remember-me cookie opening a new session. `actingAs()` and the API's bearer guard fire none,
which is why tests sign in through the form.

It is a **card in the page, not a modal**, so it can never stack on a modal a page opens by
itself (a new account's category setup). It sits above the guidance banner and is drawn apart
from it.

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

- **`welcome`**: an account younger than `finuoso.prompts.welcome_days` (14) is greeted once and
  pointed at Getting started. The age limit is what keeps an account that predates the feature
  from being greeted as a stranger. It does not replace `set-up-categories`, which is guidance
  and is not dismissible.
- **`month-review`**: once the month that has just closed has tracking, offer the budget review
  walk-through for it. The occurrence is the month (`2026-10`). Reviewing writes nothing, so
  nothing in the data could ever say it was done. That is what makes it an occasion rather than a
  condition, and why `track-last-month` (guidance) owns the untracked case instead. Priority 50,
  after `welcome`.

## What is deliberately not here yet

The rest of the plan, in ROADMAP's "Prompts and wizards" section: email (and later push) as
channels shared with guidance. A prompt can open a guided flow (`docs/wizard-rules.md`), but the
next-year budget wizard deliberately has none. "Next year has no budget" is a condition, so
`plan-next-year` guidance carries it (this doc's own test). The `Prompt` contract has no
`channels()` yet on purpose. Declaring channels nothing sends was a cost guidance paid for two
years (`Channel::Email`), and the method is additive when the sender exists.
