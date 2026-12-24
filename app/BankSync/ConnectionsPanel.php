<?php

namespace App\BankSync;

use App\BankSync\Contracts\BankDataProvider;
use App\Enums\BankConnectionStatus;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\BankConsent;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\UserClock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * What the Accounts page's Bank connections card draws, worked out once so
 * the view only prints. Every question it answers is BankConnector's or the
 * registry's — which ledgers a feed may take (keeps()), what a link would
 * default to (suggestedSyncFrom()), whether a connection is draining — so the
 * card can never offer something the server would then refuse.
 */
class ConnectionsPanel
{
    /**
     * Days without a fresh report from the bank before a linked feed's
     * "Bank data as of" is tinted. The Bridge refreshes from banks about
     * daily, so three days quiet means the bank has stopped reporting even
     * while every sync itself succeeds.
     */
    public const STALE_AFTER_DAYS = 3;

    public function __construct(private ProviderRegistry $providers, private BankConnector $connector, private WidgetNonces $nonces, private ProviderAssignment $assignment, private BankConsentTerms $consent) {}

    /**
     * @return array{
     *     enabled: bool,
     *     offered: ?BankDataProvider,
     *     moveTo: ?BankDataProvider,
     *     connections: Collection<int, BankConnection>,
     *     ledgerChoices: array<int, list<array{id: int, name: string, moving: ?string, keptBy: ?string}>>,
     *     starts: array<int, array{floor: string, today: string, choices: array<string, array{default: array<string, string>, options: list<array<string, string>>, ask: bool}>}>,
     *     held: array<int, int>,
     *     draining: array<int, bool>,
     *     nextSync: array<int, ?CarbonImmutable>,
     *     reconnectable: array<int, bool>,
     *     feedStatus: array<int, array{label: string, tone: string, asOf: ?string, stale: bool}>,
     *     setup: array<int, array<int, array{default: string, choices: list<array{id: int, name: string}>}>>,
     *     expanded: bool,
     *     connectWidget: ?array<string, mixed>,
     *     repairWidgets: array<int, array<string, mixed>>,
     *     widgetNonce: ?string,
     *     csp: array<string, list<string>>,
     *     consent: array{version: int, terms: array<string, array<string, mixed>>, needed: array<int, bool>, review: array<int, bool>, agreedAt: array<int, ?CarbonInterface>},
     * }
     */
    public function for(User $user): array
    {
        if (! config('finuoso.bank_sync.enabled')) {
            return ['enabled' => false, 'offered' => null, 'moveTo' => null, 'connections' => collect(), 'ledgerChoices' => [], 'starts' => [], 'held' => [], 'fetching' => [], 'draining' => [], 'nextSync' => [], 'reconnectable' => [], 'feedStatus' => [], 'setup' => [], 'expanded' => false, 'connectWidget' => null, 'repairWidgets' => [], 'widgetNonce' => null, 'csp' => [], 'consent' => ['version' => BankConsentTerms::VERSION, 'terms' => [], 'needed' => [], 'review' => [], 'agreedAt' => []]];
        }

        $offered = $this->providers->offered($user);
        $served = $this->providers->served();

        // A disconnected connection is kept only so its rows' identities
        // survive; there is nothing left on it for its owner to do.
        $connections = BankConnection::query()
            ->where('user_id', $user->id)
            ->where('status', '!=', BankConnectionStatus::Disconnected)
            ->with(['remoteAccounts' => fn ($q) => $q->orderBy('name'), 'remoteAccounts.account'])
            ->orderBy('id')
            ->get()
            // keeps() asks each feed's owner which provider is offered to them.
            ->each->setRelation('user', $user);

        $ledgers = Account::query()->where('user_id', $user->id)->where('active', true)->orderBy('name')->get();
        $holders = RemoteAccount::query()
            ->where('user_id', $user->id)
            ->whereNotNull('account_id')
            ->with('connection')
            ->get();

        $ledgerChoices = [];
        foreach ($connections as $connection) {
            foreach ($connection->remoteAccounts as $remote) {
                $remote->setRelation('connection', $connection);
                $ledgerChoices[$remote->id] = [];
                foreach ($ledgers as $ledger) {
                    $holder = $holders->first(fn (RemoteAccount $h) => (int) $h->account_id === (int) $ledger->id && (int) $h->id !== (int) $remote->id);
                    // A ledger a live feed keeps is still offered, marked: taking it
                    // is the owner's call, made through the confirm dialog that says
                    // what the other feed loses (the feed-change rule).
                    $keptBy = $holder !== null && $this->connector->keeps($holder, $remote) ? $holder->name : null;
                    $ledgerChoices[$remote->id][] = [
                        'id' => $ledger->id,
                        'name' => $ledger->name,
                        'moving' => $keptBy === null ? $holder?->connection->label : null,
                        'keptBy' => $keptBy,
                    ];
                }
            }
        }

        $starts = $this->starts($connections->flatMap->remoteAccounts, $ledgers);

        $held = RemoteTransaction::query()
            ->whereIn('remote_account_id', $connections->flatMap->remoteAccounts->pluck('id'))
            ->where('state', RemoteTransactionState::Held)
            ->join('remote_accounts', 'remote_accounts.id', '=', 'remote_transactions.remote_account_id')
            ->groupBy('remote_accounts.bank_connection_id')
            ->selectRaw('remote_accounts.bank_connection_id as connection_id, count(*) as total')
            ->pluck('total', 'connection_id')
            ->map(fn ($n) => (int) $n)
            ->all();

        // A connection that has staged rows but recorded no sync is waiting
        // for its provider's older history (the history rule): the card says
        // so rather than "Not synced yet" beside rows already in a ledger.
        $fetching = RemoteTransaction::query()
            ->whereIn('remote_account_id', $connections
                ->filter(fn (BankConnection $c) => $c->last_synced_at === null && $c->last_error === null)
                ->flatMap->remoteAccounts->pluck('id'))
            ->join('remote_accounts', 'remote_accounts.id', '=', 'remote_transactions.remote_account_id')
            ->distinct()
            ->pluck('remote_accounts.bank_connection_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();

        $draining = $nextSync = $reconnectable = [];
        foreach ($connections as $connection) {
            $draining[$connection->id] = $offered !== null && $offered->key() !== $connection->provider;
            $nextSync[$connection->id] = $this->nextSync($connection, $served);
            $reconnectable[$connection->id] = $this->reconnectable($connection, $served);
        }

        $feedStatus = [];
        foreach ($connections as $connection) {
            foreach ($connection->remoteAccounts as $remote) {
                $feedStatus[$remote->id] = $this->feedStatus($connection, $remote);
            }
        }

        $setup = [];
        foreach ($connections as $connection) {
            if (($rows = $this->setup($connection, $draining[$connection->id], $ledgerChoices)) !== null) {
                $setup[$connection->id] = $rows;
            }
        }

        // The card ships collapsed; it opens on its own only when something
        // on it is waiting for its owner — a connection that has failed, or a
        // bank account no ledger takes yet (a fresh connection lands here).
        $expanded = $connections->contains(fn (BankConnection $c) => $c->status === BankConnectionStatus::NeedsAttention
            || $c->last_error !== null
            || $c->remoteAccounts->contains(fn (RemoteAccount $r) => $r->account_id === null));

        return [
            'enabled' => true,
            'offered' => $offered,
            'moveTo' => $this->assignment->moveTarget($user),
            'connections' => $connections,
            'ledgerChoices' => $ledgerChoices,
            'starts' => $starts,
            'held' => $held,
            'fetching' => $fetching,
            'draining' => $draining,
            'nextSync' => $nextSync,
            'reconnectable' => $reconnectable,
            'feedStatus' => $feedStatus,
            'setup' => $setup,
            'expanded' => $expanded,
            'consent' => $this->consent($offered, $connections, $reconnectable),
            ...$this->widgets($offered, $connections, $reconnectable),
        ];
    }

    /**
     * The agreement asked before connecting (BankConsentTerms), worded for each
     * provider the card can open — the offered one, and each Reconnect's or
     * review's, which may be a draining provider's — and, per connection, what
     * the card does about it. The consent rule in docs/bank-sync-rules.md.
     *
     * - `needed`: its Reconnect asks again, since nothing on record agrees to
     *   today's wording.
     * - `review`: a working connection with no such agreement, which the card
     *   asks to agree in place (BankConnectionController::consent()), so it is
     *   not left unasked until a Reconnect that may never come.
     * - `agreedAt`: when its latest agreement standing was given, for the card's
     *   "Agreed" line, or null.
     *
     * One query for every connection's agreements, rather than neededFor() each.
     *
     * @param  Collection<int, BankConnection>  $connections
     * @param  array<int, bool>  $reconnectable
     * @return array{version: int, terms: array<string, array<string, mixed>>, needed: array<int, bool>, review: array<int, bool>, agreedAt: array<int, ?CarbonInterface>}
     */
    private function consent(?BankDataProvider $offered, Collection $connections, array $reconnectable): array
    {
        $terms = $needed = $review = $agreedAt = [];
        if ($offered !== null) {
            $terms[$offered->key()] = $this->consent->sections($offered);
        }
        $records = BankConsent::query()
            ->whereIn('bank_connection_id', $connections->pluck('id'))
            ->whereNull('withdrawn_at')
            ->get(['bank_connection_id', 'provider', 'version', 'accepted_at'])
            ->groupBy('bank_connection_id');
        foreach ($connections as $connection) {
            $own = ($records[$connection->id] ?? collect())->where('provider', $connection->provider);
            $current = $own->contains('version', BankConsentTerms::VERSION);
            $agreedAt[$connection->id] = $own->max('accepted_at');
            $needed[$connection->id] = $reconnectable[$connection->id] && ! $current;
            $review[$connection->id] = ! $reconnectable[$connection->id] && ! $current;
            if ($needed[$connection->id] || $review[$connection->id]) {
                $terms[$connection->provider] ??= $this->consent->sections($connection->provider());
            }
        }

        return ['version' => BankConsentTerms::VERSION, 'terms' => $terms, 'needed' => $needed, 'review' => $review, 'agreedAt' => $agreedAt];
    }

    /**
     * What a Widget flow needs drawn: its setup options with the nonce filled
     * in (one per page load, shared by every widget on it — whichever answer
     * posts first spends it), and the sources the page's CSP must admit, which
     * the controller hands to CspAllowances. Only for widgets actually drawn:
     * the offered provider's, and each connection Reconnect is offered on —
     * which may be a draining provider's.
     *
     * @param  Collection<int, BankConnection>  $connections
     * @param  array<int, bool>  $reconnectable
     * @return array{connectWidget: ?array<string, mixed>, repairWidgets: array<int, array<string, mixed>>, widgetNonce: ?string, csp: array<string, list<string>>}
     */
    private function widgets(?BankDataProvider $offered, Collection $connections, array $reconnectable): array
    {
        $flows = [];
        if ($offered !== null && $offered->connectFlow()->kind === ConnectKind::Widget) {
            $flows['new'] = [$offered, $offered->connectFlow()];
        }
        foreach ($connections as $connection) {
            $flow = $reconnectable[$connection->id] ? $connection->provider()->connectFlow($connection->credentials ?? []) : null;
            if ($flow?->kind === ConnectKind::Widget) {
                $flows[$connection->id] = [$connection->provider(), $flow];
            }
        }
        if ($flows === []) {
            return ['connectWidget' => null, 'repairWidgets' => [], 'widgetNonce' => null, 'csp' => []];
        }

        $nonce = $this->nonces->issue();
        $csp = [];
        $widgets = [];
        foreach ($flows as $key => [$provider, $flow]) {
            foreach ($flow->cspSources as $directive => $sources) {
                $csp[$directive] = array_values(array_unique([...($csp[$directive] ?? []), ...$sources]));
            }
            $widgets[$key] = [
                'provider' => $provider->key(),
                'script' => $flow->script,
                'options' => $flow->nonceOption === null ? $flow->options : [...$flow->options, $flow->nonceOption => $nonce],
                'session' => $flow->session,
            ];
        }
        $connect = $widgets['new'] ?? null;
        unset($widgets['new']);

        return ['connectWidget' => $connect, 'repairWidgets' => $widgets, 'widgetNonce' => $nonce, 'csp' => $csp];
    }

    /**
     * One feed's Status cell: how its connection stands, and how recently the
     * bank itself reported on the account. The second is the per-account
     * signal — a sync can succeed against a bank that has stopped updating.
     *
     * @return array{label: string, tone: string, asOf: ?string, warning: ?string, currency: ?string, stale: bool}
     */
    private function feedStatus(BankConnection $connection, RemoteAccount $remote): array
    {
        [$label, $tone] = match (true) {
            $connection->status === BankConnectionStatus::NeedsAttention => ['Paused', 'warning'],
            $remote->account_id === null => ['Not linked', 'secondary'],
            default => ['Active', 'success'],
        };
        $asOf = $remote->balance_as_of;

        return [
            'label' => $label,
            'tone' => $tone,
            // The provider's own date, never past the reader's day.
            'asOf' => $asOf === null ? null : $asOf->copy()->startOfDay()->min(UserClock::today())->format('M j, Y'),
            // What the provider said about this one account on its last report.
            'warning' => $remote->last_warning,
            'currency' => self::currencyNote($remote),
            'stale' => $tone === 'success' && $asOf !== null
                && $asOf->lessThan(CarbonImmutable::now()->subDays(self::STALE_AFTER_DAYS)),
        ];
    }

    /**
     * A feed reporting in another currency than the one every amount is shown
     * in. Nothing converts: the bank's figures are written as they come, so a
     * EUR account reads as dollars on every page. The currency was stored and
     * ignored without a word until 0.3.4. Said, not refused, since a ledger
     * kept in one foreign currency is still a usable record of itself.
     * Public so the link flash says the same sentence.
     */
    public static function currencyNote(RemoteAccount $remote): ?string
    {
        $theirs = strtoupper((string) $remote->currency);
        $ours = strtoupper(Number::defaultCurrency());
        if ($theirs === '' || $theirs === 'XXX' || $theirs === $ours) {
            return null;
        }

        return "The bank reports this account in {$theirs}. Finuoso shows every amount in {$ours} and does not convert, so its figures are written as they come.";
    }

    /**
     * What each feed's "Import from" says and offers, for every choice in its
     * ledger list — keyed by ledger id, 'new', and 'none' (unlinked, which
     * needs no date).
     *
     * The **default** is what the server does with no date
     * (BankConnector::suggestedStart()), so its value posts empty and the
     * server's own rule decides; the page only states it. **Options** appear
     * only where there is a real choice: none for a ledger an earlier feed
     * wrote into, where any other date either repeats rows or loses days. Where
     * there are options they are the default, everything available and today,
     * merged when two fall on one day, and nothing is ever offered before the
     * connection's oldest fetched day (`floor`), since nothing older exists.
     * A first feed into an existing ledger is the one place they are drawn
     * open rather than behind Change (`ask`, see choice()).
     *
     * @param  Collection<int, RemoteAccount>  $remotes
     * @param  Collection<int, Account>  $ledgers
     * @return array<int, array{floor: string, today: string, choices: array<string, array{default: array<string, string>, options: list<array<string, string>>, ask: bool}>}>
     */
    private function starts(Collection $remotes, Collection $ledgers): array
    {
        $today = UserClock::today()->toImmutable();
        $staged = RemoteTransaction::query()
            ->whereIn('remote_account_id', $remotes->pluck('id'))
            ->where('state', RemoteTransactionState::Staged)
            ->whereNotNull('posted_on')
            ->get(['remote_account_id', 'posted_on'])
            ->groupBy('remote_account_id')
            ->map(fn (Collection $rows) => $rows->map(fn (RemoteTransaction $r) => $r->posted_on->toDateString())->values());

        // Each ledger's own rows (typed or imported) inside the oldest window
        // any of these feeds can supply: what a start date would overlap.
        $floors = $remotes->map(fn (RemoteAccount $remote) => $remote->availableFrom());
        $own = $floors->isEmpty() || $ledgers->isEmpty() ? collect() : Transaction::query()
            ->whereIn('account_id', $ledgers->pluck('id'))
            ->where('source', '!=', TransactionSource::Sync)
            ->where('date', '>=', $floors->min()->toDateString())
            ->get(['account_id', 'date'])
            ->groupBy('account_id')
            ->map(fn (Collection $rows) => $rows->map(fn (Transaction $t) => $t->date->toDateString())->values());

        $starts = [];
        foreach ($remotes as $remote) {
            $floor = $remote->availableFrom();
            $waiting = $staged->get($remote->id, collect());
            $choices = ['none' => ['default' => [], 'options' => [], 'ask' => false]];
            foreach ([...$ledgers->all(), null] as $ledger) {
                [$date, $why] = $this->connector->suggestedStart($remote, $ledger);
                $sameFeed = $ledger !== null && (int) $remote->account_id === (int) $ledger->id;
                $overlap = in_array($why, ['clear', 'ledger'], true) ? $own->get($ledger->id, collect()) : collect();
                $choices[$ledger?->id ?? 'new'] = $this->choice($date, $why, $floor, $today, $waiting, $sameFeed, $overlap);
            }
            $starts[$remote->id] = ['floor' => $floor->toDateString(), 'today' => $today->toDateString(), 'choices' => $choices];
        }

        return $starts;
    }

    /**
     * A first feed into a ledger that already exists (a 'clear' or 'ledger'
     * default) is **asked** rather than stated: the default there is a
     * reading of the owner's own history, which only they can confirm, so the
     * options are drawn open with the suggestion picked, each saying how many
     * of the ledger's rows it would overlap ($overlap).
     *
     * @param  Collection<int, string>  $waiting  posted dates of the rows staged for this feed
     * @param  Collection<int, string>  $overlap  dates of the ledger's own rows, for an asked choice
     * @return array{default: array<string, string>, options: list<array<string, string>>, ask: bool}
     */
    private function choice(CarbonImmutable $date, string $why, CarbonImmutable $floor, CarbonImmutable $today, Collection $waiting, bool $sameFeed, Collection $overlap): array
    {
        // A default older than anything received writes from the oldest day
        // there is, and says so; a handover that far back has lost days.
        $gap = null;
        if ($date->lessThan($floor)) {
            $gap = $why === 'handover' ? $date : null;
            [$date, $why] = [$floor, 'everything'];
        }

        $default = $this->stop('default', $date, $why, $waiting, $overlap, $gap);
        if ($why === 'handover' || $floor->greaterThanOrEqualTo($today)) {
            return ['default' => $default, 'options' => [], 'ask' => false];
        }

        $candidates = [$default, $this->stop('everything', $floor, 'everything', $waiting, $overlap)];
        // Moving a linked feed's start later only stops it writing what it
        // has not written yet; the choice there is how far back to reach.
        if (! $sameFeed) {
            $candidates[] = $this->stop('today', $today, 'today', $waiting, $overlap);
        }

        $byDay = [];
        foreach ($candidates as $stop) {
            $byDay[$stop['date']] ??= $stop;
        }
        ksort($byDay);

        // One option left is the default alone, which is no choice at all.
        $options = count($byDay) > 1 ? array_values($byDay) : [];

        return ['default' => $default, 'options' => $options, 'ask' => $options !== [] && in_array($why, ['clear', 'ledger'], true)];
    }

    /**
     * @param  Collection<int, string>  $waiting
     * @param  Collection<int, string>  $overlap
     * @return array{key: string, label: string, value: string, date: string, readout: string}
     */
    private function stop(string $key, CarbonImmutable $date, string $why, Collection $waiting, Collection $overlap, ?CarbonImmutable $gap = null): array
    {
        $day = $date->toDateString();
        $shown = $date->format('M j, Y');
        $count = $waiting->filter(fn (string $d) => $d >= $day)->count();
        $repeats = $overlap->filter(fn (string $d) => $d >= $day)->count();

        return [
            'key' => $key,
            'label' => match ($why) {
                'everything', 'clear' => "Everything available, from {$shown}",
                'handover' => "Where the last feed left off, {$shown}",
                'ledger' => "Where this ledger's own transactions leave off, {$shown}",
                'current' => "Current start, {$shown}",
                'today' => 'Only new transactions, from today',
            },
            // The default posts nothing, so the server applies its own rule.
            'value' => $key === 'default' ? '' : $day,
            'date' => $day,
            'readout' => match ($why) {
                'everything' => "{$shown}: everything the bank has sent.",
                'clear' => "{$shown}: everything the bank has sent. Nothing in this ledger is dated from then on, so nothing is repeated.",
                'handover' => "{$shown}, where this ledger's last bank feed left off.",
                'ledger' => "{$shown}, where this ledger's own transactions leave off.",
                'current' => "{$shown}, where this feed starts now.",
                'today' => "today, {$shown}: only new transactions.",
            }
                .($gap !== null ? " This ledger's last feed left off on {$gap->format('M j, Y')}, so the days between are missing." : '')
                .($count > 0 ? ' '.trans_choice(':count received transaction will be written.|:count received transactions will be written.', $count) : '')
                .($repeats > 0 && $why !== 'clear' ? ' '.trans_choice(
                    ':count transaction already in this ledger is dated from then on; where the bank sends the same one, it is held for you to review rather than added twice.|:count transactions already in this ledger are dated from then on; where the bank sends the same one, it is held for you to review rather than added twice.',
                    $repeats,
                ) : ''),
        ];
    }

    /**
     * Whether the card offers Reconnect, and so whether its endpoint accepts
     * one: a connection needing attention, on a served provider (reconnect()
     * asks served()). Either flow — a widget repairs in place, a paste takes a
     * new token. Public so the endpoint refuses exactly what the card withholds.
     *
     * @param  array<string, BankDataProvider>|null  $served
     */
    public function reconnectable(BankConnection $connection, ?array $served = null): bool
    {
        $served ??= $this->providers->served();

        return $connection->status === BankConnectionStatus::NeedsAttention
            && isset($served[$connection->provider]);
    }

    /**
     * The one-save form for a fresh connection: every bank account with a
     * ledger already picked, so linking six accounts is one press rather than
     * six page loads (BankConnectionController::linkAll()). Offered only while
     * a live connection has several accounts and none feeds a ledger yet —
     * after that, each feed's own row is where it changes.
     *
     * A ledger another feed holds is left out: taking one is the feed-change
     * dialog's question, asked on the row. The default is a ledger of the same
     * name, each offered once; failing that, a new ledger when the owner has
     * none to choose from, and otherwise nothing — someone who already keeps
     * ledgers under their own names should not get a second set by pressing
     * Save.
     *
     * @param  array<int, list<array{id: int, name: string, moving: ?string, keptBy: ?string}>>  $ledgerChoices
     * @return ?array<int, array{default: string, choices: list<array{id: int, name: string}>}>
     */
    private function setup(BankConnection $connection, bool $draining, array $ledgerChoices): ?array
    {
        $remotes = $connection->remoteAccounts;
        if ($connection->status !== BankConnectionStatus::Active || $draining
            || $remotes->count() < 2
            || $remotes->contains(fn (RemoteAccount $remote) => $remote->account_id !== null)) {
            return null;
        }

        $rows = [];
        $taken = [];
        foreach ($remotes as $remote) {
            $free = array_values(array_filter(
                $ledgerChoices[$remote->id] ?? [],
                fn (array $choice) => $choice['keptBy'] === null && $choice['moving'] === null,
            ));
            $default = $free === [] ? 'new' : '';
            foreach ($free as $choice) {
                if (! isset($taken[$choice['id']]) && mb_strtolower(trim($choice['name'])) === mb_strtolower(trim((string) $remote->name))) {
                    $default = (string) $choice['id'];
                    $taken[$choice['id']] = true;
                    break;
                }
            }
            $rows[$remote->id] = [
                'default' => $default,
                'choices' => array_map(fn (array $choice) => ['id' => $choice['id'], 'name' => $choice['name']], $free),
            ];
        }

        return $rows;
    }

    /**
     * When Sync now may next run for this connection: now if it has never
     * synced, after the provider's own minimum interval otherwise, and never
     * (null) while it is not Active or its provider is not served. The
     * interval is the provider's statement of how often asking is worth
     * anything — the Bridge refreshes from banks about daily — so a button
     * that ignored it would spend the user's request quota on nothing new.
     *
     * @param  array<string, BankDataProvider>|null  $served
     */
    public function nextSync(BankConnection $connection, ?array $served = null): ?CarbonImmutable
    {
        $served ??= $this->providers->served();
        if ($connection->status !== BankConnectionStatus::Active || ! isset($served[$connection->provider])) {
            return null;
        }

        return $connection->last_synced_at === null
            ? CarbonImmutable::now()
            : CarbonImmutable::instance($connection->last_synced_at)->addMinutes($served[$connection->provider]->capabilities()->minIntervalMinutes);
    }
}
