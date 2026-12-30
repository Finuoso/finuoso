# Changelog

What changed in each release of Finuoso, newest first, written for the people who use it. To
upgrade an install you run yourself, read [docs/upgrade-notes.md](docs/upgrade-notes.md) instead.

<!--
Each release commit adds its section at the top, and puts the same notes in `about.changelog`
in config/finuoso.php, which the release email reads. tests/Unit/ChangelogTest.php checks that
the two match, so keep the heading exactly "## X.Y.Z" and each note on one line.

Write for someone who has never seen the code: what they can do now, or what will look
different, in everyday words. Headline changes only, with the small fixes in one closing line.
No dates.
-->

## 0.5.0

- Your Situation, in the menu under your name, keeps the facts several tools share, such as your household, your work and your taxes, so each is asked once. All of it is optional, and Don't ask stops a question coming up.
- You can restore an export into a new, empty account, from Settings → Your data. You see what the file holds before anything is written.
- Some suggestions can now do the job for you: close out a debt you have paid off, use the charges Finuoso measured on a card, or add a dashboard widget that suits what you track.
- Net worth and retirement figures are more accurate, so yours may change. A credit card linked to its debt now counts once in your net worth, and so does an investment account you link to the retirement planner. If you have used the retirement spending worksheet, open it again and check your figures.
- Importing older transactions from a file no longer changes an account's balance today. If an earlier import already threw one off, choose "Doesn't match your bank?" on its ledger and enter the bank's figure. No transactions change.
- Budget reports now go by the months you have tracked: monthly averages, Net Cash Flow, Biggest Movers and the yearly gauge leave out months with nothing entered, and the Year-End Forecast no longer reads the month under way as a finished one. Your figures may change.
- The privacy policy and terms have changed, so please read both again; they are linked at the foot of every page. If you have a bank connected, its card on the Accounts page asks you to review and agree to how your bank data is used. It keeps syncing in the meantime.
- Fixes and polish: a category can be marked as paid a few times a year, loans have their own account type, debt dates no longer skip a short month, card payments from your bank are no longer mistaken for transfers to savings, and security updates.

## 0.4.5

- Fixed an error page that could come up now and then for no clear reason.

## 0.4.4

- A passkey added in Safari on an iPhone or iPad can now sign you in.
- Security updates, including a stricter limit on password guesses.

## 0.4.3

- On the tracking worksheet, Copy a month copies one month's figures onto the months you choose, marked as estimates. Before it does, it tells you which figures it will replace.
- A linked bank account now ends up at the balance your bank shows, even when its first download brings in history from before you linked it.
- If you linked a bank account before this version, check that each one shows the same balance as your bank. If it doesn't, correct its Starting balance (Amount owed, for a card) on the Accounts page.
- Each line in Month in Review opens its Category Detail, and a top payee in Category Detail opens its transactions in the ledger.
- A card's charge forecast leaves out the interest your card issuer charges, since the payoff plan already counts it.
- Fixes and polish: a few new suggestions about your budget and plans, no more asking about months from before you joined, suggestion headings that name their topic, emails without a sign-off, and security updates.

## 0.4.2

- The offer analyzer walks you through a balance transfer or consolidation offer one question at a time.
- Every email you can turn off now ends with a one-click unsubscribe link.
- From the ledger, you can turn a transaction or a selection into a payee rule, and see which rule already files a payee.
- Retirement counts pre-tax accounts after an estimated tax in retirement (15% unless you change it), and works out your employer match from what you contribute, up to its cap. Your projection may come out lower than before.
- Life insurance now counts each future year's costs in today's dollars, allowing for what the payout earns (4% unless you change it), and counts linked pre-tax retirement money after tax. Your coverage need will change.
- Health insurance comparisons ask for your tax rates instead of assuming 0%.
- Fixes and polish: a refused offer keeps what you typed, a new needs-analysis row starts at 3% growth like guided setup, and childcare spending gets its own row instead of being counted in living expenses.

## 0.4.1

- Category lists filter as you type: type part of a name or a group to narrow them.
- On the tracking worksheet, Fill from budget fills the empty cells of the months you choose with your budget, marked as estimates.
- A savings goal can name the budget line that pays into it, and says when that line falls short of what the goal needs.
- The dashboard's budget widgets compare against the months you have tracked, not every month the calendar has passed.
- The offer analyzer caps a balance transfer at the new card's credit limit.
- When interest charges or loan payments show up for a debt that is not in the debt advisor, a suggestion points you to it.
- Fixes and polish: the dashboard notices a month you have just filled in straight away, a money cell keeps what you are typing when a save lands, a short paycheck reads as under budget, a term life policy can leave its end year blank, and the starter categories gain Childcare, Taxes and Personal Loan.

## 0.4.0

- New accounts are walked through a short setup: your categories, the accounts you want to track, and a first budget.
- Planning next year's budget has a step-by-step guide, with shortcuts for each section.
- A review walk-through takes you through a month of your budget report page by page.
- You can connect an AI assistant to read your figures, read-only, once you approve it.
- Life insurance, health insurance and the new giving planner are optional tools you turn on in Settings → Tools.
- The giving planner works out how much to give each year and how to divide it among your causes.
- Savings goals can follow an emergency-fund ladder: a starter cushion, then expensive debt, then the full reserve.
- A home or car can count toward your net worth beside its loan, and stays there once the loan is paid off.
- You can change your account's email address, confirmed from the new inbox.
- A suggestion's button now takes you straight to the fix, and afterwards says whether it worked.
- If you haven't signed in for a few weeks, a weekly email shows what Finuoso would have told you. You can turn it off.
- Fixes and polish throughout, including security updates.

## 0.3.7

- The debt Overview now states what you owe, shows how your debts have gone since Finuoso first saw them, and lists the payoff order the way your extra payment goes.
- On the tracking worksheet, a cell's ledger figure now opens the transactions behind it, with that month's budget beside them, on a phone too.
- A savings goal with a target date now tells you when it falls behind.
- The retirement chart can show just your saving years or the whole plan, and a plan can now raise, cut or stop your contributions from a chosen age.
- Dismissing a suggestion now asks what you mean: Not now brings it back on a date you can see, and Got it hides it until it is next checked.
- The Next-Year Planner shows the likely range around each projected figure.
- Fixes and polish: a balance transfer's suggested payment now covers the old card's pay-by deadline, buttons and headings stay whole on a phone, close chart labels no longer overprint, and the ledger popover stays open once it loads.

## 0.3.6

- Changing or resetting your password now signs you out on every other device and disconnects your connected apps, so a stolen password stops working everywhere at once. Sign out everywhere else no longer asks for your password.
- Stronger sign-in protection: repeated wrong passwords for one account are now limited no matter how many different places they come from.
- Bank sync keeps less of your data: a bank account you have not linked to a ledger keeps only its last 90 days, and disconnecting a bank deletes everything it had not added to your ledger. The privacy policy has been updated to say so.
- Fixes and polish: security updates to passkeys and to the server and browser libraries, Forgot password no longer reveals whether an address has an account, import files you never finished are cleared after a day, and an email address entered with capital letters at setup no longer stops you signing in.

## 0.3.5

- The privacy policy and terms have been updated, and creating an account now asks you to agree to them.
- An app you haven't opened in a while now stays on Connected apps, so you can still disconnect it.
- The suggestion about expensive debt beside savings now quotes the rate a card charges today, even during a 0% promotion.
- Pressing Enter in the life-insurance Needs Analysis setup now moves forward a step instead of back.
- Importing a YNAB file now picks its Category column rather than the combined group and category one.
- Fixes and polish: the life-insurance coverage chart shrinks to fit narrow screens and paper instead of being cut off, the Seasonality report keeps its shading when printed, and app sign-ins are fairer to phones sharing a mobile network.

## 0.3.4

- A transaction wrongly marked "the same one" can now be unpaired, from the Paired list on the bank review page.
- A slow first bank sync, or Sync now, no longer ends in an error page: it carries on in the background.
- A bank account that reports in another currency is now flagged. Its amounts are still not converted.
- Account for ongoing charges on a debt now saves the charge it shows as chosen.
- Fixes and polish: a tidier Bank connections card, a smoother Next Steps card, and updated libraries.

## 0.3.3

- Finuoso is now open source, under the GNU Affero General Public License: anyone can read the code or run their own copy.
- The ledger now fits a phone screen. Each transaction shows its category under the payee, where a tap changes it, and a note appears as an icon beside it.
- Tables that used to scroll sideways on a phone, among them held transactions, Update your balances, accounts and the plan comparisons, now stack each row so it reads without scrolling.
- Category pickers can list your categories alphabetically instead of by group: choose it in Settings → Appearance.
- Fixes and polish: security updates to the server software, and a rule Finuoso proposes keeps a merchant's whole name, such as TRADER JOE'S rather than TRADER JOE.

## 0.3.2

- The ledger can now review categories for every uncategorized row, not just synced ones: Review categories, in the ledger header, suggests a category for each merchant, and you answer Use, Not now or Never, or file it somewhere else.
- When a bank sync files transactions under a category on its own, the review now shows what it filed, once, so nothing is categorized behind your back.
- If you keep filing one payee under the same category, Finuoso offers to remember it as a rule.
- A new suggestion reminds you when synced transactions have waited over a month for a category review.
- Fixes and polish: after a bulk edit, the ledger no longer shows stale category pickers.

## 0.3.1

- A new Category Detail report reads one budget line in full: which months carried it, its history, what it is made of and its top payees. A line running over budget now gets a suggestion that opens it.
- Reminders to update stale debt balances and savings figures now appear on the debt advisor and savings pages, and Update your balances saves only the rows you tick.
- Connecting a bank to an account that already has history now asks where the bank feed should start.
- Fixes and polish: dashboard widgets fit their own width.

## 0.3.0

- Added bank sync: connect a bank through SimpleFIN Bridge and new transactions arrive in your ledger on their own, from the Bank connections card on the Accounts page.
- Synced transactions are checked against what you have already entered or imported, so connecting a bank to an account with history does not double anything. One that might be a duplicate is held on a new review page, where you say whether it is the same transaction or a different one.
- Synced transactions that still need a category are gathered behind one link at the top of the ledger, with a suggested category you can accept in one click.
- A connection can be reconnected in place when your bank asks you to sign in again, and Finuoso emails you if a bank feed stops. You can turn that email off in Settings.
- The budget report has six new reports: Where to Focus, Month in Review, Year-End Forecast, Plan Accuracy, Seasonality and a Next-Year Planner.
- When you itemize a budget line, Finuoso can suggest the repeating charges it finds in your ledger as items.
- The privacy policy now covers bank connections: what is kept, which service is involved, who can read a connection’s access, and how to end it.

## 0.2.7

- The health insurance comparison now shows how each plan's total is reached in one side-by-side table, so you can compare plans line by line. Hovering over a care level highlights it across every plan.
- When you add a health plan, you can name a new person in its "Offered through" list directly, so you no longer need to visit the Care estimate tab first.
- When importing a tracking worksheet, you can change the category choices you already applied without starting over and uploading the file again.
- Money you send to a person through Zelle, Venmo or Cash App is no longer guessed to be a Transfer when you import a bank file. Finuoso leaves it for you to file, unless you have filed that person before or have a rule for them.
- This release updates the server software Finuoso runs on to close several security vulnerabilities.
- Fixes and polish: the health comparison is easier to read on a phone, 2027 FSA elections are checked against the new limit, and the break-even chart and three more suggestions now link to help.

## 0.2.6

- The health insurance chart of how your costs change with your care offers a view of one person's care again, now counting the rest of your household's bills so the figures are realistic.
- A health plan whose summary lists a separate embedded deductible for family coverage can now record it, so one person's expensive year is no longer underpriced and the plan no longer shows a false warning.
- The health insurance charts are easier to read, with clearer labels and explanations of what each one shows.
- Error pages now appear inside Finuoso with a plain explanation and a way back.

## 0.2.5

- Health insurance plan premiums can now be entered per month as well as per paycheck, so a figure copied from a monthly cost sheet is no longer overstated.
- A health plan covering several people now warns you when only a self-only premium has been entered, since everyone would otherwise be priced at the self-only rate.
- This release updates the server software Finuoso runs on to close several security vulnerabilities.
- The health insurance chart of how your costs change with your care no longer offers a view of one person's care on its own, which made costs look higher than they are. It is set aside while we rework it to show something more useful.
- Fixes and polish: the health plan form no longer squeezes its fields on smaller screens and says which unit its premiums are typed in, and the error message at the top of a page can now be closed.

## 0.2.4

- The dashboard can now be restored to its default widgets, a dashboard you clear stays empty instead of refilling itself, and a spotlight widget can be pointed at a different account, goal or category without removing it.
- A savings goal with a target date now shows how much to save each month to reach it on time.
- Ledger imports now recognize the Outflow and Inflow columns in a YNAB export.
- Fixes and polish throughout: a cell note that fails to save now stays open and says why, and the suggestions about promotional rates and employer matching now link to help.

## 0.2.3

- This release updates the server software Finuoso runs on to close a serious security vulnerability.
- The Debts, Retirement Accounts and Coverage Plans tables now sort when you click a column heading.
- Life insurance line items are now reordered by dragging them within their section, instead of typing a sort number.
- A bank file whose long payee or memo starts with a symbol such as a minus sign now imports instead of failing.
- Interface improvements throughout the app for better user experience.

## 0.2.2

- Health insurance comparisons can now split a household across plans, such as you on your employer's plan and your spouse and children on theirs, with a premium for each coverage tier.
- The Debts tab keeps a history of the balances you report and shows how each debt has moved since, set against what the minimum payments alone would have done.
- With Accounts turned off, Settings can now delete the stored account and transaction data for good.
- A savings goal set aside for a low-rate debt now points out when another debt costs more and should come first.
- Fixes throughout: the dashboard's debt-free date follows your current course, a plan that keeps a balance on a debt now says "Targets met" rather than "Debt-free", and an amount retyped while the previous one was still saving can no longer be lost.

## 0.2.1

- Added Health Insurance: compare next year's plans by what each would actually cost your household at low, medium and high care and in the worst case, counting premiums, HSA, FSA and HRA money, and the tax saved.
- Health insurance comparisons chart where plans trade places as care grows, price what-if events such as a surgery under every plan, simulate many possible years, and project the HSA over time.
- Help pages can pop out into their own window, open on the topic for the page you are on, and show the full table of contents beside the article.
- The tracking worksheet and budget planner now undo and redo saved amounts with Ctrl+Z and Ctrl+Shift+Z.
- Reliability and security fixes behind the scenes, including the nightly backups.

## 0.2.0

- Added Help: a documentation section reached from the account menu, plus "What is this?" links beside the figures and suggestions.
- The life-insurance needs analysis now opens with a guided setup that explains each kind of need and seeds its rows from your own debts, accounts, budget and retirement savings, instead of a blank grid.
- Savings goals can now be 'Finished' and debts marked paid off in one step when the goal's money is what cleared the debt.
- Added Update your balances: one screen for every figure that changes monthly but that the app cannot watch directly.
- The budget report's group-totals chart can now expand a group into its categories, and either a group or a single category can be clicked to take it out of the chart.
- Settings adds 'Your data': download everything the app holds about you as JSON or a zip, or delete the account entirely.
- Security hardening throughout: passwords now checked against known breaches, improved login behavior.
- Interface polish throughout, including the budget report's chart legend and two new suggestions for a goal reached and a debt paid off.

## 0.1.8

- The ledger can now be exported as CSV or QIF, alongside the existing import.
- Ledger import now suggests a category by payee when a file has no category column, first from your past choices, then a bundled reference table.
- An import preview row can create or edit the categorization rule that resolved it, without a trip to Settings.
- The ledger gains bulk editing: select rows to categorize, rename, mark cleared, or delete them together.
- Each active ledger filter now shows as a clearable chip, and the filter bar handles medium-small screens better.
- The ledger import remembers each account's column layout, so the next file from the same source arrives already mapped.
- Savings goals can now calculate a target: months of expense, a year of a budget line, or a life insurance coverage gap.
- "Show my math" links now walk through the arithmetic behind a computed figure or projection.
- The tracking worksheet can clear a month's entries or refill them from the ledger by clicking the month heading.
- Interface polish throughout, including split transactions shown inline and the ledger's transfer payee.

## 0.1.7

- Added an idle-session timeout: a warning appears before you're signed out after a period of inactivity.
- The offer analyzer now lets you weigh a balance transfer or consolidation loan against several balances at once instead of just one.
- Retirement's risk presets are now grounded in a stated stocks/bonds/cash mix that shifts along a glide path as you near retirement, replacing three fixed return assumptions.
- Added Follow-ups: after applying a debt plan or retirement strategy, a checklist of what to go do out in the world, like calling the bank or updating payroll.
- Leaving Retirement with unsaved slider changes now shows an in-app warning describing what would be lost instead of relying only on the browser's generic prompt.
- Added transaction splits, so a single ledger entry can be divided across multiple categories.
- Account, savings goal and debt names must now be unique.
- The guidance widget's Later and Dismiss actions are clearer about what each does, and snoozed items default to a week instead of a month.
- Interface and reliability polish throughout, including the debt payment axis and detail, budget planner, and ledger.

## 0.1.6

- Retirement's balance chart now marks the danger zone where your combination of contribution and spending can no longer be sustained, live as you move either slider.
- The chart's "best/worst case" toggle is replaced by "Run simulation" button that runs a Monte Carlo model replacing the prior shading that was far too wide to be useful.
- The guided spend worksheet stages its answer to the spend slider instead of saving over your other settings, rounds to whole dollars, and the page tells you when something is unsaved and offers a Reset.
- Retirement health is now measured against the pot your drawdown actually needs; a manually set target is still honored but nudges you toward what we calculated instead of reading as healthy when it isn't.
- A linked credit card you're still using now accounts for its ongoing charges in the debt payoff plan, and a plan can change course at a date instead of only stating one.
- The ledger drops the transfer tag, adds an inline category picker, and turns Memo into an icon you click to read; credit card balances are entered and shown as amount owed, not negative.
- CSV transaction import now auto-categorizes from the payee, not just the category column.
- The guidance page hides deferred items and eliminated the irrelevant, and the dashboard's Next Steps card now shows one suggestion at a time with a carousel.
- A form left open too long now says the page expired and offers a way back instead of a dead end, and modals no longer discard your entry on a stray click outside them.
- Interface improvements throughout the app, including mobile layouts for the financial planning tools.

## 0.1.5

- Retirement has been enhanced with additional analysis tools: A library of strategies each show their own projection, and can be applied when you are ready to make the change
- The retirement Overview draws a balance chart over time, with a contribution slider and a spend slider you can move live to see what each buys, plus "Set as my contribution/spending" to make either one real.
- A guided worksheet estimates what retirement will cost, seeded from what you already track, your budget, or your bare category groups.
- The debt advisor's Overview gained a "What would paying more buy me?" card showing what a bigger monthly payment buys across your whole portfolio, with a one-click "Set as my monthly amount".
- Fixed a bug where the payoff-strategy chart on Overview double-counted uncategorized debts and threw the bands off; Budgeted for Debt now shows the breakdown behind its recommendation.
- A debt can link to its matching credit card account, and the extra-payment field was retired in favor of the new payment controls.
- A never-pays-off debt now gets a one-click fix, and "How to pay these off" moved from the Overview tab to the Debts tab.
- Interface improvements throughout the app.

## 0.1.4

- The debt advisor is now three tabs. With the new Plans tab you can compare options then easily convert to your real debts. Analyze and offer to see if you can save on interest.
- A debt can name the budget category that pays it, so the extra payment is derived from your budget instead of guessed.
- The worksheet accepts credits. Refunds, chargebacks and corrected double charges are recorded as negative amounts, and the CSV importers no longer turn a refund into a second charge.
- A new Avg/mo column reports each row's pace for the year against its monthly budget, tinted ahead or behind and updating as you type.
- Importing a tracking CSV reads the file's own sign convention and offers to correct it, and several rows that land on one category are added together instead of refused.
- The budget report exports as printer friendly (for PDF) or a CSV. The spending gauge now divides by the months you have actually tracked rather than the months that have passed.
- Remembered CSV import names have moved to their own Import Memory tab in Settings.
- Interface improvements throughout the app.

## 0.1.3

- The app now suggests what to do next: a Next Steps widget on the dashboard, or a banner if widget is disabled or start page is changed. Full list is found in user menu. Suggestions can be disabled in settings.
- A new account can add past years instead of starting with an empty chart: estimate a year from memory, upload a worksheet CSV, or adopt a year of totals from the ledger.
- Manage Budgets gives budget years a home of their own, and the planner now shows a running Budget Remaining figure.
- Savings goals can be ongoing with no target date, these are now tracked simply as funded or not. Over 100% is now shown and highlighted.
- The budget report reads from whichever year you select rather than always the current year and its header stays visible while you scroll.
- A note now opens in a popover you can read at a glance, with an Edit button to go furthr instead of opening the editor. (with fancy colors!)
- The life-insurance needs analysis explains each kind of need as you pick it, and marks which fields are optional.
- Free-text fields warn if what you've typed looks like it might be a full account number. Please don't store any PII in the database!
- A Feedback option in the user menu sends a message straight to the app's support address.
- Interface and security improvements throughout the app.

## 0.1.2

- Budget amounts can be shown per year or per month, and the planner remembers which you picked.
- New View menu on the planner toggles group headings, adds last year's figures and row notes.
- A pencil on any budget row opens the category editor directly so renaming or deleting one category no longer requires a trip through Edit Categories mode.
- The worksheet can show a single month instead of the whole year, with that month's budget and your ledger's own figure beside each cell.
- The budget report is rebuilt around charts: spending gauges, a month-by-month over/under, group and category totals across every tracked year, the biggest movers year over year, and a savings-rate trend.
- The planner, the worksheet and the report remember the year you were looking at, so moving between them keeps your place.
- Rates take four decimal places everywhere, so a 3.125% APR is stored exactly as you entered it.
- The page behind an open dialog no longer scrolls away on a phone, and returns you where you were when you close it.
- Interface improvements throughout the app for better user experience.

## 0.1.1

- Life insurance is now three tabs over one scenario: Overview, Needs Analysis and Coverage Plans. Scenarios management now has its own page.
- The wide grids now take advantage of the full page width, and their month headings stay put under the navbar as you scroll the page.
- A zoom control appears on a grid only when it does not already fit, which can now fit twelve months on a phone in landscape.
- The ledger drops its least useful columns as the screen narrows instead of scrolling sideways, so the payee is always readable.
- A budget group subtotal now counts only the categories in its own section.
- Sign-in, password reset and account recovery are rate limited against automated guessing, and repeated attempts raise an alert.

## 0.1.0

- Plan a budget for the year, breaking any line into sub-items and annotating it with a note.
- Track what you actually spend month by month, with cells tinted where they drift from the plan.
- Export and re-import the tracking worksheet as CSV, and import bank CSVs into an optional account ledger.
- Review the year in a budget report, and set savings goals against it.
- Project retirement, order a debt payoff, and size life-insurance coverage year by year.
- Arrange the dashboard from a set of widgets, in whatever order suits you.
- Sign in with a password, a Google account, or a passkey; new accounts are invite-only.
- Works on a phone, and can be installed to the home screen.
