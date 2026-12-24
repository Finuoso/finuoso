<?php

namespace App\Http\Controllers;

use App\BankSync\BankConnector;
use App\BankSync\BankConsentTerms;
use App\BankSync\BankSyncer;
use App\BankSync\ConnectFlow;
use App\BankSync\ConnectionsPanel;
use App\BankSync\ConnectKind;
use App\BankSync\Exceptions\ConnectionRefused;
use App\BankSync\Exceptions\ProviderException;
use App\BankSync\Exceptions\SyncOutlastedRequest;
use App\BankSync\ProviderAssignment;
use App\BankSync\ProviderRegistry;
use App\BankSync\SyncReport;
use App\BankSync\WidgetNonces;
use App\Enums\BankConnectionStatus;
use App\Jobs\SyncBankConnection;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Support\CurrentUser;
use App\Support\RowQuota;
use App\Support\UserClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The Accounts page's half of what finuoso:bank-connect does from the console:
 * connect through the offered provider, repair, link, sync now, disconnect.
 * Every decision is BankConnector's — this validates, calls, and words the
 * outcome — so the two surfaces cannot disagree. See docs/bank-sync-rules.md.
 *
 * Inside the accounts-enabled group, and 404s while bank sync is off, so
 * neither switch can leave a door open the page no longer draws.
 */
class BankConnectionController extends Controller
{
    /**
     * How long an inline sync may fetch before the rest is handed to the
     * queue. Read before each chunk after the first, so the worst case is this
     * plus one provider request (SimpleFIN's 30-second ceiling): about 50
     * seconds, inside nginx's 60-second fastcgi_read_timeout. A routine sync is
     * one chunk and never reaches the check.
     */
    private const INLINE_BUDGET_SECONDS = 20;

    public function __construct(private BankConnector $connector, private WidgetNonces $nonces, private BankConsentTerms $consent) {}

    public function store(Request $request, ProviderRegistry $registry): RedirectResponse
    {
        $this->ensureEnabled();
        $provider = $registry->offered(CurrentUser::get());
        abort_if($provider === null, 404);
        $flow = $provider->connectFlow();
        $data = $request->validate(['provider' => ['required', 'string']]);
        // Before the answer is read, so a refusal here leaves a widget's nonce
        // unspent (the consent rule in docs/bank-sync-rules.md).
        $this->consent->ensureAccepted($request, $this->consentField($flow));
        [$input, $nonce, $field] = $this->flowInput($request, $flow);

        // Recorded before the provider is asked for anything: the agreement
        // comes first, and stays on record even if the claim then fails.
        $consent = $this->consent->record(CurrentUser::get(), $provider, $request);
        $connection = $this->attempt($field, fn () => $this->connector->connect(
            CurrentUser::get(), $data['provider'], $input, $nonce,
        ));
        $consent->forceFill(['bank_connection_id' => $connection->id])->save();

        // The connection exists from here on, so a failure listing its accounts
        // — the provider's, or the row quota's — is its state on the page, not
        // a refusal of the modal.
        try {
            $warnings = $this->connector->discover($connection);
        } catch (ProviderException|ValidationException $e) {
            $this->connector->noteFailure($connection, $e);

            return redirect()->route('accounts.index')->with('status', "Connected to {$provider->label()}, but its accounts could not be listed yet. {$connection->last_error}");
        }

        return redirect()->route('accounts.index')->with('status', trim(
            "Connected to {$provider->label()}. Choose a ledger for each account below. ".implode(' ', $warnings)
        ));
    }

    /**
     * Move a user kept on a retiring provider to the instance's, for good:
     * nothing they can reach moves them back. Their old connections drain from
     * here, which the card then says over each one (the offered-and-served rule).
     */
    public function move(ProviderAssignment $assignment): RedirectResponse
    {
        $this->ensureEnabled();
        $target = $assignment->move(CurrentUser::get());

        // A second tab, or a page drawn before the provider changed: there is
        // nothing to move to, so say where they stand rather than refuse.
        return redirect()->route('accounts.index')->with('status', $target === null
            ? 'Your bank connections already go through the provider this server offers.'
            : "New bank connections now go through {$target->label()}. Connect your bank through it, then pick each ledger below its new account.");
    }

    /**
     * What a widget can only have as it opens (ConnectFlow::$session), asked by
     * bank-widget.js at the click: for a new connection through the provider
     * offered to this user, or for the Reconnect of one of theirs the card
     * offers it on, and nothing else, since each answer is a request this
     * server makes to the provider. JSON only. A new connection is held to the
     * cap here as well as in connect(), so nobody signs in at their bank only
     * to be refused afterwards.
     */
    public function widgetSession(Request $request, ConnectionsPanel $panel, ProviderRegistry $registry): JsonResponse
    {
        $this->ensureEnabled();
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:32'],
            'connection' => ['nullable', 'integer'],
        ]);
        $user = CurrentUser::get();

        if (isset($data['connection'])) {
            $connection = BankConnection::query()->where('user_id', $user->id)->find($data['connection']);
            abort_unless($connection !== null && $connection->provider === $data['provider'] && $panel->reconnectable($connection), 404);
            $provider = $connection->provider();
            $repairing = $connection->credentials ?? [];
        } else {
            $provider = $registry->offered($user);
            abort_unless($provider !== null && $provider->key() === $data['provider'], 404);
            $repairing = [];
            app(RowQuota::class)->ensureRoom(BankConnection::class, $user->id);
        }
        abort_unless($provider->connectFlow($repairing)->session, 404);

        try {
            return response()->json(['options' => $provider->widgetSession((string) $user->id, $repairing)]);
        } catch (ProviderException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Reconnect: new credentials on the same connection, links intact. */
    public function update(Request $request, BankConnection $bankConnection, ConnectionsPanel $panel): RedirectResponse
    {
        $this->ensureEnabled();
        $this->authorizeConnection($bankConnection);
        // Exactly what the card offers Reconnect on — never a disconnected row,
        // which would revive a connection past the cap.
        abort_unless($panel->reconnectable($bankConnection), 404);
        $flow = $bankConnection->provider()->connectFlow($bankConnection->credentials ?? []);
        // Asked again only when nothing on record agrees to today's wording
        // for this connection (BankConsentTerms::neededFor()), as the card shows.
        $asking = $this->consent->neededFor($bankConnection);
        if ($asking) {
            $this->consent->ensureAccepted($request, $this->consentField($flow));
        }
        [$input, $nonce, $field] = $this->flowInput($request, $flow);

        if ($asking) {
            $this->consent->record(CurrentUser::get(), $bankConnection->provider(), $request, $bankConnection);
        }
        $this->attempt($field, fn () => $this->connector->reconnect($bankConnection, $input, $nonce));
        try {
            $this->connector->discover($bankConnection);
        } catch (ProviderException|ValidationException $e) {
            $this->connector->noteFailure($bankConnection, $e);

            return redirect()->route('accounts.index')->with('status', "{$bankConnection->label} is connected again, but its accounts could not be listed yet. {$bankConnection->last_error}");
        }

        return redirect()->route('accounts.index')->with('status', "{$bankConnection->label} is connected again.");
    }

    /**
     * Agree for a working connection, in place: one made before consent was
     * asked for, or whose agreement predates today's wording. The card offers
     * it so a connection that never needs a Reconnect is still asked (the
     * consent rule in docs/bank-sync-rules.md). Nothing is claimed or synced.
     */
    public function consent(Request $request, BankConnection $bankConnection): RedirectResponse
    {
        $this->ensureEnabled();
        $this->authorizeConnection($bankConnection);
        abort_if($bankConnection->status === BankConnectionStatus::Disconnected, 404);

        $label = $bankConnection->label ?? $bankConnection->provider()->label();
        // A second tab, or a page drawn before the agreement landed: say where
        // it stands rather than record it twice.
        if (! $this->consent->neededFor($bankConnection)) {
            return redirect()->route('accounts.index')->with('status', "Your agreement for {$label} is already on record.");
        }
        $this->consent->ensureAccepted($request, 'consent');
        $this->consent->record(CurrentUser::get(), $bankConnection->provider(), $request, $bankConnection);

        return redirect()->route('accounts.index')->with('status', "Thanks. Your agreement for {$label} is on record.");
    }

    public function destroy(BankConnection $bankConnection): RedirectResponse
    {
        $this->ensureEnabled();
        $this->authorizeConnection($bankConnection);
        $this->connector->disconnect($bankConnection);

        return redirect()->route('accounts.index')->with('status', "Disconnected {$bankConnection->label}. Its transactions stay in your ledgers.");
    }

    /** What saving a change to this feed would do — fetched by the confirm dialog, never written. */
    public function previewLink(Request $request, RemoteAccount $remoteAccount): JsonResponse
    {
        $this->ensureEnabled();
        abort_unless((int) $remoteAccount->user_id === CurrentUser::id(), 404);
        [$target, $syncFrom] = $this->linkInput($request, $remoteAccount);

        return response()->json($this->connector->previewLink($remoteAccount, $target, $syncFrom)->toArray());
    }

    /**
     * Point a bank account's feed at a ledger, a new ledger, or nothing. A change to a
     * feed that is already linked (or one that takes a ledger from another live feed)
     * must arrive confirmed, so the server enforces what the dialog shows; the
     * confirm carries three answers: move the rows already written, reset the ones
     * deleted from the ledger (unlinking only), and — implied by confirming — take
     * a ledger from the feed holding it.
     */
    public function link(Request $request, RemoteAccount $remoteAccount, BankSyncer $syncer): RedirectResponse
    {
        $this->ensureEnabled();
        abort_unless((int) $remoteAccount->user_id === CurrentUser::id(), 404);
        [$target, $syncFrom] = $this->linkInput($request, $remoteAccount);
        $impact = $this->connector->previewLink($remoteAccount, $target, $syncFrom);

        $confirmed = $request->boolean('confirmed');
        if ($impact->needsConfirm && ! $confirmed) {
            return redirect()->route('accounts.index')->withErrors(['bank' => 'That change needs confirming. Review what it does and confirm it.']);
        }

        $creating = $target === 'new';
        $ledger = $target instanceof Account ? $target : null;
        $move = $confirmed && $request->boolean('move') && $impact->move->movable() > 0 && $target !== null;
        $reset = $confirmed && $request->boolean('reset') && $impact->resettable > 0;
        $moved = $released = 0;

        try {
            DB::transaction(function () use ($remoteAccount, &$ledger, &$moved, &$released, $creating, $move, $reset, $impact, $syncFrom, $confirmed) {
                // Moving rows means the feed carries on from where it already was,
                // not from a handover date worked out against a ledger it has not
                // written to; an explicit date still wins.
                $from = $syncFrom ?? ($move && $remoteAccount->sync_from ? CarbonImmutable::instance($remoteAccount->sync_from) : null);

                if ($creating) {
                    $from ??= $this->connector->suggestedStart($remoteAccount, null)[0];
                    $ledger = $this->connector->createLedgerFor($remoteAccount, $move ? $impact->move->sum : 0.0);
                }
                $this->connector->link($remoteAccount, $ledger, $from, takeOver: $confirmed && $impact->takeOverFrom !== null);
                if ($move) {
                    $moved = $this->connector->moveWrittenRows($impact->move, $ledger);
                }
                // "Not linked / Reset", confirmed past its duplicate warning.
                if ($reset) {
                    $released = $this->connector->reset($remoteAccount);
                }
            });
        } catch (ConnectionRefused $e) {
            return redirect()->route('accounts.index')->withErrors(['bank' => $e->getMessage()]);
        } catch (ValidationException $e) {
            // The row-quota rule refusing the new ledger; nothing was saved.
            return redirect()->route('accounts.index')->withErrors(['bank' => collect($e->errors())->flatten()->first()]);
        }

        if ($ledger === null) {
            $said = array_filter([
                $impact->currentlyLinked ? "{$remoteAccount->name} is no longer linked." : null,
                $released > 0 ? "Reset {$remoteAccount->name}: ".trans_choice(':count transaction will|:count transactions will', $released).' be written again when it is linked.' : null,
            ]);

            return redirect()->route('accounts.index')->with('status', $said === [] ? "{$remoteAccount->name} is not linked." : implode(' ', $said));
        }

        // The feed's staged rows are already here: write them now rather than
        // leaving a fresh link looking inert until the provider may be asked again.
        $notes = [];
        try {
            [$written, $held] = $syncer->promoteStaged($remoteAccount);
            if ($written + $held > 0) {
                $notes[] = trans_choice(':count transaction written|:count transactions written', $written)
                    .($held > 0 ? ', '.trans_choice(':count held back as a possible duplicate|:count held back as possible duplicates', $held) : '').'.';
            }
        } catch (ValidationException $e) {
            return redirect()->route('accounts.index')->withErrors(['bank' => 'Linked, but the rows could not be written: '.collect($e->errors())->flatten()->first()]);
        }

        if ($moved > 0) {
            array_unshift($notes, trans_choice(':count transaction moved|:count transactions moved', $moved)." from {$impact->fromLedger}.");
        }
        $notes[] = $this->firstSync($remoteAccount->connection, $syncer);
        $notes[] = ConnectionsPanel::currencyNote($remoteAccount) ?? '';

        return redirect()->route('accounts.index')->with('status', trim(($creating ? "Created {$ledger->name}. " : '')
            ."{$remoteAccount->name} now feeds {$ledger->name}, from ".$remoteAccount->fresh()->sync_from->format('M j, Y').'. '.implode(' ', $notes)));
    }

    /**
     * Every account of a fresh connection, linked in one save — the form a
     * connection shows while none of its accounts feeds a ledger. Linking them
     * one at a time was a page load per account, then a Sync now nothing had
     * said was needed. Each choice is a ledger of the owner's, the word "new",
     * or nothing (left for later), and each start is the date posted for it
     * (`starts`, the page's Import from) or, blank, the page's own default
     * (suggestedStart): everything the bank has for a new ledger, and for one
     * that already exists, where its own rows leave off. Nothing here can
     * touch a feed that is already linked, so there is nothing to confirm;
     * changing one afterwards is link()'s, with its dialog.
     */
    public function linkAll(Request $request, BankConnection $bankConnection, BankSyncer $syncer): RedirectResponse
    {
        $this->ensureEnabled();
        $this->authorizeConnection($bankConnection);
        $floor = $bankConnection->availableFrom()->toDateString();
        $data = $request->validate([
            'links' => ['required', 'array', 'max:200'],
            'links.*' => ['nullable', 'regex:/^(new|\d+)$/'],
            'starts' => ['nullable', 'array', 'max:200'],
            'starts.*' => ['nullable', 'date', 'before_or_equal:'.UserClock::today()->toDateString(), 'after_or_equal:'.$floor],
        ], [
            'starts.*.before_or_equal' => 'The start date must be today or earlier.',
            'starts.*.after_or_equal' => 'The bank has sent nothing older than '.CarbonImmutable::parse($floor)->format('M j, Y').'.',
        ]);
        $starts = array_filter($data['starts'] ?? [], fn ($date) => $date !== null && $date !== '');

        $remotes = $bankConnection->remoteAccounts()->whereNull('account_id')->get()->keyBy('id');
        $picked = [];
        foreach ($data['links'] as $remoteId => $choice) {
            if ($choice !== null && $choice !== '' && $remotes->has((int) $remoteId)) {
                $picked[(int) $remoteId] = $choice;
            }
        }
        if ($picked === []) {
            return redirect()->route('accounts.index')->withErrors(['bank' => 'Choose a ledger for at least one bank account.']);
        }

        $ids = array_map('intval', array_filter($picked, fn (string $choice) => $choice !== 'new'));
        if (count($ids) !== count(array_unique($ids))) {
            return redirect()->route('accounts.index')->withErrors(['bank' => 'A ledger can be fed by one bank account. Pick a different ledger for each.']);
        }
        // Resolved inside the owner's own accounts, as linkInput() does.
        $ledgers = Account::forUser()->where('active', true)->findMany(array_values($ids))->keyBy('id');
        abort_unless($ledgers->count() === count($ids), 404);

        $linked = [];
        try {
            DB::transaction(function () use ($picked, $remotes, $ledgers, $starts, &$linked) {
                foreach ($picked as $remoteId => $choice) {
                    $remote = $remotes[$remoteId];
                    $ledger = $choice === 'new' ? null : $ledgers[(int) $choice];
                    // Never before what this bank account still holds: the page
                    // offers no older day (RemoteAccount::availableFrom()), and
                    // the connection-wide floor validated above can be older
                    // than an account's under the unlinked-retention rule.
                    $from = isset($starts[$remoteId])
                        ? CarbonImmutable::parse($starts[$remoteId])->max($remote->availableFrom())
                        : $this->connector->suggestedStart($remote, $ledger)[0];
                    $ledger ??= $this->connector->createLedgerFor($remote);
                    $this->connector->link($remote, $ledger, $from);
                    $linked[] = $remote;
                }
            });
        } catch (ConnectionRefused $e) {
            return redirect()->route('accounts.index')->withErrors(['bank' => $e->getMessage().' Link that account on its own row to choose what happens.']);
        } catch (ValidationException $e) {
            return redirect()->route('accounts.index')->withErrors(['bank' => collect($e->errors())->flatten()->first()]);
        }

        try {
            foreach ($linked as $remote) {
                $syncer->promoteStaged($remote);
            }
        } catch (ValidationException $e) {
            return redirect()->route('accounts.index')->withErrors(['bank' => 'Linked, but the rows could not be written: '.collect($e->errors())->flatten()->first()]);
        }

        return redirect()->route('accounts.index')->with('status', trim(
            trans_choice('Linked :count bank account.|Linked :count bank accounts.', count($linked)).' '.$this->firstSync($bankConnection, $syncer)
            .' '.implode(' ', array_filter(array_map(
                fn (RemoteAccount $remote) => ($note = ConnectionsPanel::currencyNote($remote)) ? "{$remote->name}: {$note}" : null,
                $linked,
            )))
        ));
    }

    /**
     * A connection that has never synced fetches its history the moment
     * something is linked, inline for the reason sync() gives: the reader is
     * looking at the page that shows the result. Before this a fresh link sat
     * empty until Sync now was pressed or the schedule came round, up to six
     * hours later. Returns what to say, or nothing when it had synced already.
     */
    private function firstSync(BankConnection $connection, BankSyncer $syncer): string
    {
        if ($connection->fresh()->last_synced_at !== null) {
            return '';
        }

        try {
            $report = $syncer->sync($connection, budgetSeconds: self::INLINE_BUDGET_SECONDS);
        } catch (SyncOutlastedRequest) {
            SyncBankConnection::dispatch($connection);

            return "The bank's history is still being fetched. It will appear in a minute or two.";
        } catch (ProviderException $e) {
            return "The bank's history could not be fetched yet: {$e->getMessage()} It will be tried again on its own.";
        }
        if ($report->skipped !== null) {
            return '';
        }
        if ($report->failed !== null) {
            return "The bank's history could not be fetched yet: {$report->failed}";
        }

        return "Fetched the bank's history: "
            .trans_choice(':count transaction written|:count transactions written', $report->written)
            .($report->held > 0 ? ', '.trans_choice(':count held back as a possible duplicate|:count held back as possible duplicates', $report->held) : '')
            .'.'.self::historyNote($report);
    }

    /**
     * The link form's two inputs: the target (a ledger of the owner's, the word
     * "new", or null for unlinked) and the optional start date — which may not
     * predate what the connection has received, since nothing older exists to
     * write and the page never offers it.
     *
     * @return array{0: Account|string|null, 1: ?CarbonImmutable}
     */
    private function linkInput(Request $request, RemoteAccount $remote): array
    {
        $floor = $remote->availableFrom()->toDateString();
        $data = $request->validate([
            // A ledger's id, or the word "new" for one made from this bank account.
            'account_id' => ['nullable', 'regex:/^(new|\d+)$/'],
            'sync_from' => ['nullable', 'date', 'before_or_equal:'.UserClock::today()->toDateString(), 'after_or_equal:'.$floor],
        ], [
            'sync_from.before_or_equal' => 'The start date must be today or earlier.',
            'sync_from.after_or_equal' => 'The bank has sent nothing older than '.CarbonImmutable::parse($floor)->format('M j, Y').'.',
        ]);

        // Resolved inside the owner's own accounts, so another user's id is
        // simply not found rather than reaching link()'s own refusal.
        $target = match (true) {
            ($data['account_id'] ?? null) === null => null,
            $data['account_id'] === 'new' => 'new',
            default => Account::forUser()->where('active', true)->findOrFail($data['account_id']),
        };

        return [$target, ($data['sync_from'] ?? null) ? CarbonImmutable::parse($data['sync_from']) : null];
    }

    /**
     * Sync one connection inline, the console's --now: the reader is looking
     * at the page that will show the result, and a queued job would answer a
     * press with nothing. A fetch that outlasts INLINE_BUDGET_SECONDS is the
     * exception, queued rather than left to 504. Spaced by the provider's own interval
     * (ConnectionsPanel::nextSync()), and behind the bank-sync-now limiter for
     * the presses that interval cannot see — a failed sync records no
     * last_synced_at, so without it a provider that is down would be asked
     * again on every press.
     */
    public function sync(BankConnection $bankConnection, BankSyncer $syncer, ConnectionsPanel $panel): RedirectResponse
    {
        $this->ensureEnabled();
        $this->authorizeConnection($bankConnection);

        $next = $panel->nextSync($bankConnection);
        if ($next === null || $next->isFuture()) {
            return redirect()->route('accounts.index')->withErrors(['bank' => $next === null
                ? "{$bankConnection->label} cannot sync right now."
                : "{$bankConnection->label} synced recently. It can sync again ".$next->diffForHumans().'.']);
        }

        try {
            $report = $syncer->sync($bankConnection, budgetSeconds: self::INLINE_BUDGET_SECONDS);
        } catch (SyncOutlastedRequest) {
            SyncBankConnection::dispatch($bankConnection);

            return redirect()->route('accounts.index')->with('status', "{$bankConnection->label} is taking a while to answer, "
                .'so the sync carries on in the background. Its transactions will appear in a minute or two.');
        } catch (ProviderException $e) {
            return redirect()->route('accounts.index')->withErrors(['bank' => $e->getMessage()]);
        }

        if ($report->skipped !== null) {
            return redirect()->route('accounts.index')->withErrors(['bank' => "Not synced: {$report->skipped}."]);
        }
        if ($report->failed !== null) {
            return redirect()->route('accounts.index')->withErrors(['bank' => $report->failed]);
        }

        return redirect()->route('accounts.index')->with('status', "Synced {$bankConnection->label}: "
            .trans_choice(':count transaction written|:count transactions written', $report->written)
            .($report->held > 0 ? ', '.trans_choice(':count held back as a possible duplicate|:count held back as possible duplicates', $report->held) : '')
            .'.'.self::historyNote($report));
    }

    /** The provider is still gathering older transactions, and the engine will ask again on its own. */
    private static function historyNote(SyncReport $report): string
    {
        return $report->historyPending
            ? ' The bank is still sending older transactions; they will be fetched in a few minutes.'
            : '';
    }

    /**
     * What the card posted for this flow, as claim() input, the nonce to
     * verify it against, and the field an error belongs on.
     *
     * A **Paste** flow posts its one field from the connect modal. A **Widget**
     * flow posts the widget's answer as JSON (`widget`) beside the nonce the
     * page opened it with — a nonce this session issued and has not spent, or
     * the answer is refused before the provider is asked anything. The answer's
     * shape is the adapter's business: it is decoded, bounded and handed over,
     * and the adapter proves it (verifyConnect) before claiming it.
     *
     * @return array{0: array<string, mixed>, 1: ?string, 2: string}
     */
    private function flowInput(Request $request, ConnectFlow $flow): array
    {
        if ($flow->kind === ConnectKind::Paste) {
            $data = $request->validate([
                $flow->consoleField => ['required', 'string', 'max:2000'],
            ], [], [$flow->consoleField => $flow->label]);

            return [[$flow->consoleField => trim($data[$flow->consoleField])], null, $flow->consoleField];
        }

        $data = $request->validate([
            'widget' => ['required', 'string', 'max:8000'],
            'nonce' => ['required', 'string', 'max:100'],
        ]);
        if (! $this->nonces->consume($data['nonce'])) {
            throw ValidationException::withMessages(['bank' => 'That connection window has expired. Open it again from this page.']);
        }
        $answer = json_decode($data['widget'], true, 6);
        if (! is_array($answer) || array_is_list($answer)) {
            throw ValidationException::withMessages(['bank' => 'The bank connection did not finish. Try connecting again.']);
        }

        return [$answer, $data['nonce'], 'bank'];
    }

    /** Where a missing agreement is said: the modal's checkbox, or the card for a widget, which has no form of its own. */
    private function consentField(ConnectFlow $flow): string
    {
        return $flow->kind === ConnectKind::Paste ? 'consent' : 'bank';
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function attempt(string $field, callable $call): mixed
    {
        try {
            return $call();
        } catch (ProviderException|ConnectionRefused $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }

    private function ensureEnabled(): void
    {
        abort_unless(config('finuoso.bank_sync.enabled'), 404);
    }

    private function authorizeConnection(BankConnection $connection): void
    {
        abort_unless((int) $connection->user_id === CurrentUser::id(), 404);
    }
}
