# Assets

What a household owns beyond its accounts: a home, a vehicle, anything else with a resale value.
Assets exist so that net worth counts what a loan paid for and not only what is still owed on it.
A mortgage of $250k with no house beside it reads as −$250k. This covers `App\Models\Asset`,
`/assets`, the debt modal's *What this loan pays for* block, and anything that totals net worth.

## The asset rule

- **An asset is its own record, and the debt points at it.** `assets` holds `name`, `kind`
  (`App\Enums\AssetKind`: home, vehicle, other), `value` and `valued_on`. `debt_accounts.asset_id`
  is nullable, **not unique** (a mortgage and a home-equity line share one house) and
  `nullOnDelete`.
- **This is what makes paying a loan off safe.** The close-out rule in `docs/debt-rules.md`
  takes a closed debt out of every reader through `open()`, so closing it removes the liability
  and leaves the asset where it was. Not: a value stored on the debt, which would leave net worth
  on the day the house became fully yours.
  Deleting the debt touches the asset not at all. Deleting the asset leaves the loan standing and
  only blanks its *Pays for* line.
- **Two doors, one set of rules.** The debt modal's optional block can pick an existing asset or
  create one in the same save (`asset_id=new` plus `asset_name`/`asset_kind`/`asset_value`). That
  is the moment people think of it. `/assets` (`AssetController`) is where an asset with no loan
  lives, such as a car owned outright or a paid-off home, and where any asset is renamed,
  revalued or removed. Both validate through `Asset::rules()`. `DebtAccountController` creates
  the asset **last**, after every debt rule has passed, and `store()`/`update()` run in one
  transaction, so a refused debt leaves no orphan asset.
- **Not a module, not behind `accounts-enabled`.** A house exists whether or not the ledger is on,
  and a user with no assets sees nothing of this but one footer link on the net worth widget.

## The net-worth-only rule

**An asset feeds net worth and nothing else.** A house is not money anyone can pay a debt with.
If an asset reached `PaymentCapacityService`, `EmergencyLadder`, a savings-goal target or the
retirement pot, the app would start suggesting someone clear their car loan with their house.

`AssetTest::test_only_the_known_surfaces_read_assets` holds this structurally: it lists every
file under `app/` that names the model, and fails on a new one, so adding a reader means editing
that list. A runtime check beside it confirms the capacity
service answers identically with and without a $900k asset.

Readers today are the net worth widget (`NetWorthWidget::data()`, which `GlanceSnapshot` and the
MCP `FinancialSnapshot` reuse, so the phone and an assistant see the same total), the assets page,
the debt modal and Debts tab, the balance review, and the data export. The suggestion to add the net
worth widget (`SuggestNetWorthWidgetRule`) asks only whether an asset exists, never what it is worth.

Life insurance's `Asset` line-item kind is deliberately **not** linked to it. Survivors usually go
on living in the house, so a home should not offset the need by default. A reader who wants that
can still type the figure as a line item.

## Including property is the reader's choice

`dashboard.net_worth_assets` (a `ViewPreference`, default **on**) decides whether net worth counts
assets. On by default because a mortgage counts in full against net worth, and leaving out the
house it bought is the more misleading figure. Off is a legitimate choice: plenty of people keep
their home out because it is not money they can spend.

- A **view preference, not a widget setting.** The widget-settings mechanism is a single subject
  picker built for spotlights. The preference also belongs to the reader rather than to one
  widget row, so `/glance` and the MCP snapshot answer the same way for the same person.
- Its switch sits on the widget's *Property* row and only appears once an asset exists. It
  decides what the server totals, so it carries `data-view-pref-reload` (the `debt.axis_plans`
  shape).
- While off, `asset_total` is `null`, never `0`. `/glance`'s `assets` field is null too, and the
  close-out sentence says the asset *stays on your Assets page* rather than *stays in your net
  worth*.

## Values are typed, dated and never projected

- **`valued_on` is when somebody last vouched for the value.** It is server-written and absent
  from `$fillable`. `Asset::booted()` sets it on create and moves it to today when `value`
  changes. A rename or a change of kind leaves it alone, which is why it is not `updated_at`:
  renaming the car must not make a three-year-old figure look fresh.
- **Saving the edit modal with the value unchanged does not move it**, unlike a debt, whose edit
  modal is a confirmation. An asset's edit form says when the value was last set. The place to
  vouch for an unchanged figure is `/balances`, where a ticked asset is set to today exactly as a
  ticked debt is touched.
- **No growth or depreciation rate, and nothing fetched.** Any default rate per kind would be an
  invented number standing in for the reader's own, and the balance freshness rule in
  `docs/debt-rules.md` forbids committing a projection anyway. There is no home- or car-value
  feed either, matching the bundled-never-fetched stance. The copy says a rough figure, or the
  purchase price, is fine to start. If a rate ever arrives, it comes as an *offer behind a button*
  on `/balances`, the way an unlinked debt's walked-forward balance does.

## The close-out sentence

Closing a secured debt is the moment a reader wonders what happens to the house. The Debts tab
renders `data-debt-asset-note` on the row's *Paid off* button, a sentence composed in Blade, and
`closeout.js` only shows or hides it. It is not part of `CloseoutService::preview()`, which states
what the close-out *writes*. Nothing about the asset is written.
