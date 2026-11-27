<?php

namespace App\Console\Commands;

use App\Enums\MerchantLabel;
use App\Support\MerchantNormalizer;
use Illuminate\Console\Command;

/**
 * Regenerates the bundled merchant tables from the source dataset.
 *
 * A development command, run by hand: its output is a PHP file that is
 * **committed**, exactly as MarketAssumptions' figures are written into the
 * class rather than fetched. Nothing in the app calls this, nothing schedules
 * it, and the app owns no outbound HTTP client for it to use — see the bundled
 * merchant data rule in docs/csv-import-rules.md.
 *
 * Usage:
 *   php artisan finuoso:build-merchant-model path/to/transactions-synthetic.csv
 */
class BuildMerchantModel extends Command
{
    protected $signature = 'finuoso:build-merchant-model
        {csv : Path to the source dataset CSV (description,category)}
        {--holdout=0.15 : Fraction of rows held back to score against}
        {--min-count=8 : Times a phrase must appear before it can enter the lexicon}
        {--min-purity=0.85 : Share of a phrase rows that must agree on one label}
        {--min-full=3 : Times a phrase must stand alone as a whole descriptor}
        {--min-variety=4 : Distinct continuations that also qualify a phrase as a name}
        {--seed=20260905 : Shuffle seed, so a rebuild is reproducible}';

    protected $description = 'Rebuild the bundled merchant lexicon from the source dataset';

    public function handle(): int
    {
        $path = $this->argument('csv');
        if (! is_readable($path)) {
            $this->error("Cannot read {$path}");

            return self::FAILURE;
        }

        $rows = $this->readRows($path);
        $this->info(sprintf('Read %d labeled rows.', count($rows)));

        [$train, $holdout] = $this->split($rows, (float) $this->option('holdout'));
        $this->info(sprintf('Training on %d, scoring against %d.', count($train), count($holdout)));

        $lexicon = $this->mineLexicon($train);
        $this->info(sprintf('Lexicon: %d phrases.', count($lexicon)));

        $score = $this->scoreLexicon($lexicon, $holdout);
        $this->line(sprintf(
            '  answered %.1f%% of holdout rows, and was right on %.1f%% of those.',
            $score['coverage'] * 100,
            $score['precision'] * 100,
        ));

        file_put_contents(
            base_path('app/Support/Data/MerchantLexicon.php'),
            $this->renderLexicon($lexicon, $score),
        );
        $this->info('Wrote app/Support/Data/MerchantLexicon.php');

        return self::SUCCESS;
    }

    /**
     * @return list<array{candidates: list<string>, label: string}>
     */
    private function readRows(string $path): array
    {
        $handle = fopen($path, 'r');
        fgetcsv($handle, 0, ',', '"', '');

        $rows = [];
        while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            if (count($row) < 2 || MerchantLabel::tryFrom($row[1]) === null) {
                continue;
            }

            // The dataset writes its own direction prefix. Strip it so the
            // normalizer sees what a bank descriptor actually looks like, but
            // keep it: which way the money went is what tells a purchase from a
            // refund, and mining ignores that at its peril (see mineLexicon).
            $direction = str_starts_with(strtolower($row[0]), '[credit]') ? 'credit' : 'debit';
            $description = preg_replace('/^\[(?:debit|credit)\]\s*/i', '', $row[0]);
            $candidates = MerchantNormalizer::candidates($description);
            if ($candidates === []) {
                continue;
            }

            // candidates are longest-first, so the first is the whole key.
            $rows[] = [
                'candidates' => $candidates,
                'full' => $candidates[0],
                'label' => $row[1],
                'direction' => $direction,
            ];
        }
        fclose($handle);

        return $rows;
    }

    /**
     * @param  list<array{candidates: list<string>, label: string}>  $rows
     * @return array{0: list<mixed>, 1: list<mixed>}
     */
    private function split(array $rows, float $holdout): array
    {
        mt_srand((int) $this->option('seed'));
        shuffle($rows);
        $cut = (int) round(count($rows) * (1 - $holdout));

        return [array_slice($rows, 0, $cut), array_slice($rows, $cut)];
    }

    /**
     * Words that are banking vocabulary rather than anybody's name. None may
     * stand alone as a lexicon key, however cleanly the source data happens to
     * separate them: "account" reads as Fees only because this dataset's fee
     * lines all begin "ACCOUNT ...", and a real "ACCOUNT TRANSFER" would then
     * be filed as a bank charge.
     */
    private const STOPWORDS = [
        'account', 'payment', 'payments', 'deposit', 'deposits', 'withdrawal',
        'transfer', 'transfers', 'advance', 'monthly', 'annual', 'recurring',
        'service', 'services', 'card', 'check', 'debit', 'credit', 'online',
        'mobile', 'auto', 'automatic', 'bill', 'billing', 'purchase', 'store',
        'company', 'inc', 'llc', 'corp', 'group', 'the', 'and', 'from', 'to',
    ];

    /**
     * Count every phrase a row could be keyed by, then keep the ones that are
     * both common enough to be a merchant and consistent enough to be a claim.
     *
     * Three filters, and the third is the one that matters. A phrase appearing
     * under two labels in real proportion is not a merchant, it is a word —
     * "payment", "monthly" — and the purity floor keeps those out. The count
     * floor keeps out a merchant seen twice, whose apparent purity means
     * nothing. Neither was enough on its own: because every candidate prefix
     * gets counted, a word that merely *begins* a family of descriptors scores
     * as pure and common without ever having been a merchant. "ADVANCE AUTO
     * PARTS" made "advance" read as Transportation, "ACCOUNT CLOSURE FEE" made
     * "account" read as Fees, and — the one that shows the cost — the fake
     * employer in "ACME CORP PAYROLL" made "acme" read as Income, so a trip to
     * Acme Markets would have been offered as a paycheck.
     *
     * So a phrase must also **stand alone as a whole descriptor** often enough
     * to prove it is a name rather than the start of a sentence. That is what
     * a merchant is: the thing that can be the entire line.
     *
     * @param  list<array{candidates: list<string>, full: string, label: string}>  $rows
     * @return array<string, string> phrase => label
     */
    private function mineLexicon(array $rows): array
    {
        $counts = [];
        $standalone = [];

        $continuations = [];

        foreach ($rows as $row) {
            foreach ($row['candidates'] as $phrase) {
                $counts[$phrase][$row['direction']][$row['label']]
                    = ($counts[$phrase][$row['direction']][$row['label']] ?? 0) + 1;

                // What word follows this phrase in the descriptor it came from.
                if ($phrase !== $row['full']) {
                    $rest = substr($row['full'], strlen($phrase) + 1);
                    $continuations[$phrase][strtok($rest, ' ')] = true;
                }
            }
            $standalone[$row['full']] = ($standalone[$row['full']] ?? 0) + 1;
        }

        $minCount = (int) $this->option('min-count');
        $minPurity = (float) $this->option('min-purity');
        $minFull = (int) $this->option('min-full');
        $minVariety = (int) $this->option('min-variety');
        $lexicon = [];

        foreach ($counts as $phrase => $byDirection) {
            if ((array_sum(array_map('array_sum', $byDirection))) < $minCount) {
                continue;
            }

            // **A name, or the start of one sentence?** Two ways to qualify,
            // and a phrase needs either. It can *stand alone* as a whole
            // descriptor often enough to prove it is what a statement calls the
            // merchant. Or its continuations can be *various*: "uber trip" is
            // followed by a different city and auth code every time, which is
            // noise wrapping a name, whereas "advance" is followed by "auto"
            // essentially always, because it is not a name at all but the first
            // word of one. Diversity is what tells those apart, and it is why
            // this is not simply a count.
            //
            // Standing alone was the only test at first, and it dropped Uber
            // outright: no two "UBER *TRIP <CITY> <CODE>" lines are the same
            // string, so the whole key never repeats.
            if (($standalone[$phrase] ?? 0) < $minFull
                && count($continuations[$phrase] ?? []) < $minVariety) {
                continue;
            }

            // **Judged on money going out, wherever there is any.** This dataset
            // labels a refund by the direction the money moved — "Payment
            // Refund: NETFLIX" is Income, not Subscription — which is a claim
            // about the transaction and not about the merchant. Pooling both
            // directions therefore splits every merchant that has ever been
            // refunded, and the purity floor then drops it: Netflix, Spotify,
            // CVS and Uber were all missing for exactly this reason, which no
            // synthetic holdout score would ever have shown, because the same
            // split is in the holdout.
            //
            // A merchant is what you buy there, so the debit side decides. The
            // credit side is consulted only when there is no debit side at all,
            // which is how an employer's payroll line gets in as Income. The
            // runtime direction guard covers the rest: an Income label is never
            // suggested against money going out.
            $byLabel = $byDirection['debit'] ?? [];
            if (array_sum($byLabel) < $minCount) {
                $byLabel = $byDirection['credit'] ?? [];
            }

            $total = array_sum($byLabel);
            if ($total < $minCount) {
                continue;
            }

            if (! str_contains($phrase, ' ') && in_array($phrase, self::STOPWORDS, true)) {
                continue;
            }

            // A phrase with no letters in it is not a name. "76" is a real fuel
            // brand and still not worth having: it would match the leading
            // number of any descriptor that opens with one, and PHP would store
            // it as an *integer* array key, which is a second way for the table
            // to behave unlike every other entry in it.
            if (! preg_match('/\p{L}/u', $phrase)) {
                continue;
            }

            arsort($byLabel);
            $label = array_key_first($byLabel);
            if ($minPurity > $byLabel[$label] / $total) {
                continue;
            }

            $lexicon[$phrase] = $label;
        }

        // A phrase whose shorter form already says the same thing is dead
        // weight: "publix university" adds nothing over "publix". Dropping it
        // is what keeps the table to merchants rather than to their addresses.
        foreach (array_keys($lexicon) as $phrase) {
            $words = explode(' ', $phrase);
            for ($length = count($words) - 1; $length >= 1; $length--) {
                $shorter = implode(' ', array_slice($words, 0, $length));
                if (isset($lexicon[$shorter]) && $lexicon[$shorter] === $lexicon[$phrase]) {
                    unset($lexicon[$phrase]);
                    break;
                }
            }
        }

        ksort($lexicon);

        return $lexicon;
    }

    /**
     * @param  array<string, string>  $lexicon
     * @param  list<array{candidates: list<string>, label: string}>  $rows
     * @return array{coverage: float, precision: float}
     */
    private function scoreLexicon(array $lexicon, array $rows): array
    {
        $answered = 0;
        $right = 0;

        foreach ($rows as $row) {
            foreach ($row['candidates'] as $phrase) {
                if (isset($lexicon[$phrase])) {
                    $answered++;
                    $right += $lexicon[$phrase] === $row['label'] ? 1 : 0;
                    break;
                }
            }
        }

        return [
            'coverage' => $rows === [] ? 0.0 : $answered / count($rows),
            'precision' => $answered === 0 ? 0.0 : $right / $answered,
        ];
    }

    /**
     * @param  array<string, string>  $lexicon
     * @param  array{coverage: float, precision: float}  $score
     */
    private function renderLexicon(array $lexicon, array $score): string
    {
        $entries = '';
        foreach ($lexicon as $phrase => $label) {
            $entries .= sprintf("        %s => %s,\n", var_export($phrase, true), var_export($label, true));
        }

        $replacements = [
            '{{ASOF}}' => now()->format('Y-m'),
            '{{COUNT}}' => (string) count($lexicon),
            '{{COVERAGE}}' => number_format($score['coverage'] * 100, 1),
            '{{PRECISION}}' => number_format($score['precision'] * 100, 1),
            '{{ENTRIES}}' => rtrim($entries, "\n"),
        ];

        return str_replace(
            array_keys($replacements),
            array_values($replacements),
            file_get_contents(__DIR__.'/stubs/merchant-lexicon.stub'),
        );
    }
}
