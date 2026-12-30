<?php

namespace App\Services;

use App\BankSync\SuggestionReview;
use App\Enums\AccountType;
use App\Models\Account;
use App\Models\RefusedTransferPair;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Support\MerchantNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds a card payment recorded twice, once in the account it left and once on
 * the card, and offers to link the two as a transfer. Offered in the ledger's
 * review and never applied by itself. See the card-payment rule in
 * docs/transfer-rules.md.
 */
class CardPaymentPairing
{
    /** How far apart the two banks may date one payment. */
    private const DAYS = 5;

    /** The newest payments onto cards worth looking at; an older one was seen long ago. */
    private const LIMIT = 2000;

    /** What Plaid calls either side of one, as App\BankSync stores its hint. */
    private const BANK_HINT = 'credit card payment';

    public function __construct(private readonly TransferService $transfers) {}

    /**
     * The payments this ledger holds one side of, newest first. Worked out over
     * all of the user's ledgers and then narrowed, so both sides' ledgers offer
     * the same pairs, and a rival in a third account still makes one unclear.
     *
     * @return Collection<int, CardPaymentOffer>
     */
    public function offers(Account $account): Collection
    {
        if ($account->type->isLiability() && $account->type !== AccountType::CreditCard) {
            return collect();
        }

        $accounts = Account::query()->where('user_id', $account->user_id)->get(['id', 'type']);
        $cards = $accounts->where('type', AccountType::CreditCard)->pluck('id');
        $payers = $accounts->reject(fn (Account $a) => $a->type->isLiability())->pluck('id');
        if ($cards->isEmpty() || $payers->isEmpty()) {
            return collect();
        }

        $columns = ['id', 'account_id', 'date', 'payee', 'memo', 'amount'];
        $ins = $this->loose($cards)->where('amount', '>', 0)
            ->orderByDesc('date')->limit(self::LIMIT)->get($columns);
        if ($ins->isEmpty()) {
            return collect();
        }

        $outs = $this->loose($payers)
            ->whereIn('amount', $ins->map(fn (Transaction $t) => '-'.$t->amount)->unique()->values())
            ->where('date', '>=', $ins->last()->date->copy()->subDays(self::DAYS))
            ->get($columns);
        if ($outs->isEmpty()) {
            return collect();
        }

        $pairs = $this->clear($ins, $outs, $account->user_id)
            ->filter(fn (array $pair) => in_array($account->id, [$pair[0]->account_id, $pair[1]->account_id], true));
        $rows = Transaction::query()->with(['account', 'category'])->findMany($pairs->flatten(1)->pluck('id'))->keyBy('id');

        return $pairs
            ->map(fn (array $pair) => new CardPaymentOffer($rows[$pair[0]->id], $rows[$pair[1]->id]))
            ->sortByDesc(fn (CardPaymentOffer $offer) => $offer->in->date)
            ->values();
    }

    /**
     * Carry out the review's answers. The offers are worked out again first, so
     * a row changed since the dialog was drawn, or a forged pair, matches
     * nothing.
     *
     * @param  array<string, array{action?: string}>  $answers  keyed by the offer's token
     * @return array{linked: int, refused: int}
     */
    public function apply(Account $account, array $answers): array
    {
        $done = ['linked' => 0, 'refused' => 0];
        $offers = $answers === [] ? collect() : $this->offers($account)->keyBy('token');

        DB::transaction(function () use ($answers, $offers, &$done) {
            foreach ($answers as $token => $answer) {
                $offer = $offers->get((string) $token);
                if ($offer === null) {
                    continue;
                }
                if (($answer['action'] ?? null) === SuggestionReview::USE) {
                    $done['linked'] += (int) $this->transfers->link($offer->out, $offer->in);
                } elseif (($answer['action'] ?? null) === SuggestionReview::DISMISS) {
                    RefusedTransferPair::remember($offer->out, $offer->in);
                    $done['refused']++;
                }
            }
        });

        return $done;
    }

    /** Ordinary rows in these accounts: neither linked already nor split. */
    private function loose(Collection $accountIds)
    {
        return Transaction::query()->whereIn('account_id', $accountIds)
            ->whereNull('transfer_id')->whereDoesntHave('splits');
    }

    /**
     * The pairs with no rival: each side is the other's one best match. Both
     * sides reading as a card payment beats one doing so, which is what tells
     * the payment from a grocery bill that happened to cost the same. Two that
     * are equally good are nobody's to guess between, so neither is offered.
     *
     * @return Collection<int, array{Transaction, Transaction}>
     */
    private function clear(Collection $ins, Collection $outs, int $userId): Collection
    {
        $byAmount = $outs->groupBy(fn (Transaction $t) => ltrim((string) $t->amount, '-'));
        $near = [];
        foreach ($ins as $in) {
            foreach ($byAmount->get((string) $in->amount, []) as $out) {
                if (abs($in->date->diffInDays($out->date)) <= self::DAYS) {
                    $near[] = [$out, $in];
                }
            }
        }
        if ($near === []) {
            return collect();
        }

        $ids = collect($near)->flatten(1)->pluck('id')->unique()->values();
        $hinted = RemoteTransaction::query()->whereIn('transaction_id', $ids)->whereNotNull('category_hint')
            ->pluck('category_hint', 'transaction_id')
            ->filter(fn (string $hint) => mb_strtolower($hint) === self::BANK_HINT);
        $refused = RefusedTransferPair::query()->where('user_id', $userId)
            ->get(['out_transaction_id', 'in_transaction_id'])
            ->mapWithKeys(fn (RefusedTransferPair $p) => [$p->out_transaction_id.'-'.$p->in_transaction_id => true]);

        $forIn = $forOut = [];
        foreach ($near as $key => [$out, $in]) {
            $score = (int) ($hinted->has($out->id) || MerchantNormalizer::paysACard($out->payee, $out->memo))
                + (int) ($hinted->has($in->id) || MerchantNormalizer::isPaymentReceived($in->payee, $in->memo));
            if ($score > 0 && ! $refused->has($out->id.'-'.$in->id)) {
                $forIn[$in->id][$key] = $forOut[$out->id][$key] = $score;
            }
        }

        $best = function (array $scores): ?int {
            $top = array_keys($scores, max($scores), true);

            return count($top) === 1 ? $top[0] : null;
        };

        return collect($forIn)
            ->map($best)
            ->filter(fn (?int $key) => $key !== null && $best($forOut[$near[$key][0]->id]) === $key)
            ->map(fn (int $key) => $near[$key])
            ->values();
    }
}
