<?php

namespace App\Http\Controllers;

use App\Support\Markdown;
use Carbon\CarbonImmutable;
use Illuminate\View\View;
use RuntimeException;

/**
 * The privacy policy and the terms, served from `resources/legal/*.md`.
 *
 * **Outside the `auth` group, deliberately.** The help corpus at `/help` is the
 * obvious place for prose like this and is the wrong one: every route there sits
 * behind authentication, and the moment somebody most wants to read a privacy
 * policy is while deciding whether to accept an invitation — before they have an
 * account at all.
 *
 * Markdown rather than Blade for the same reason the help corpus is: this is
 * prose that gets edited by whoever is answering for it, and a paragraph should
 * not require knowing Blade. `App\Support\Markdown` is shared with the help
 * parser so both render the same way.
 *
 * `config('finuoso.about.links')` points at these by default, so the About page
 * and the footer link them with no configuration — while still letting a
 * deployment point `FINUOSO_PRIVACY_URL` at its own document instead.
 */
class LegalController extends Controller
{
    private const DOCUMENTS = [
        'privacy' => 'Privacy policy',
        'terms' => 'Terms of service',
    ];

    public function show(string $document): View
    {
        abort_unless(isset(self::DOCUMENTS[$document]), 404);

        $path = resource_path("legal/{$document}.md");

        abort_unless(is_file($path), 404);

        [$updated, $markdown] = self::split($document, file_get_contents($path));

        return view('legal.show', [
            'title' => self::DOCUMENTS[$document],
            // The file's own `# Heading` is the page's heading, so the layout
            // must not print a second one above it.
            'body' => Markdown::render($this->resolve($markdown)),
            'updated' => $updated,
        ]);
    }

    /**
     * The document's own `updated:` date, and the Markdown after it.
     *
     * Stated in the file rather than read from its modification time, which is
     * what this used to do: a fresh checkout or image build stamps every file
     * with the moment it was copied, so each release told readers the policy
     * had just changed, while the Changes sections promise that a change is
     * never made quietly. **Change the date whenever the wording changes.** A
     * file without it is refused outright rather than shown undated.
     *
     * @return array{0: CarbonImmutable, 1: string}
     */
    public static function split(string $document, string $raw): array
    {
        if (! preg_match('/\A---\R(.*?)\R---\R/s', $raw, $block)
            || ! preg_match('/^updated:\s*(\d{4}-\d{2}-\d{2})\s*$/m', $block[1], $date)) {
            throw new RuntimeException("resources/legal/{$document}.md must open with a --- block stating `updated: YYYY-MM-DD`.");
        }

        return [CarbonImmutable::createFromFormat('!Y-m-d', $date[1]), substr($raw, strlen($block[0]))];
    }

    /**
     * Fill the placeholders these documents carry.
     *
     * `{{fees}}` and `{{governing_law}}` are whole sections of the terms, each
     * rendered from one per-instance setting (`about.fees`,
     * `about.governing_law`) and absent while it is blank. They are the
     * operator's commitments rather than the software's, so the public text
     * cannot make them on anybody's behalf.
     *
     * `{{operator}}` names who the reader's agreement is with. Both documents
     * say "the operator" throughout, which is right for a public tree that
     * every self-hoster ships, and wrong for any one instance until something
     * says who that is. Unconfigured, it says plainly that nobody has.
     *
     * `{{support}}` exists because the privacy policy makes a promise the app
     * cannot otherwise keep. Every data right it names is routed to
     * Settings → Your data, which is behind authentication — so the reader it
     * fails is precisely the one most likely to need it: somebody locked out, or
     * somebody who wants their records removed and cannot sign in to do it.
     *
     * An unconfigured deployment gets a sentence saying so rather than a dead
     * link or a silent gap. That is the honest answer and it is also a visible
     * one: a policy that reads "no support address has been configured" is a
     * policy whose operator will notice.
     */
    private function resolve(string $markdown): string
    {
        $support = config('finuoso.about.support_contact');

        $replacement = $support
            ? "You can reach the operator of this instance at **{$support}**. That is the "
                .'address to use for a question about this policy, for a copy of your data, or '
                .'to have your account removed when you cannot sign in to do it yourself.'
            : '_No support address has been configured for this instance. If you were invited '
                .'here, reply to the invitation email — it comes from the person who runs it._';

        $operator = config('finuoso.about.operator_name');

        $operatorLine = $operator
            ? "This instance of Finuoso is run by **{$operator}**, called \"the operator\" below."
            : '_No operator has been named for this instance. "The operator" below means whoever '
                .'runs it: if you were invited here, the person who sent the invitation._';

        return strtr($markdown, [
            '{{support}}' => $replacement,
            '{{operator}}' => $operatorLine,
            '{{fees}}' => self::feesSection((string) config('finuoso.about.fees')),
            '{{governing_law}}' => self::governingLawSection((string) config('finuoso.about.governing_law')),
        ]);
    }

    private static function feesSection(string $policy): string
    {
        $body = match ($policy) {
            'free' => 'Using this instance of Finuoso costs nothing. If that ever changes, you '
                .'will be told before any fee applies, and nothing will be charged without your '
                .'agreement.',
            'grandfathered' => 'Finuoso is free to use today. Paid plans may be introduced in the '
                .'future. If they are, you will be told before any of them begins, and **an account '
                .'opened before paid plans begin keeps a free plan**: you can stay on it, or choose '
                .'to upgrade then or at any later time. Nothing will be charged without your '
                .'agreement.',
            // The last paragraph is what lets an instance move here from
            // `grandfathered` without breaking its word, and with no date to keep.
            'early-access' => 'Finuoso is free to use during early access. **A subscription will be '
                .'required later, for every account, including one opened during early access.** You '
                .'will be told by email at least 60 days before that begins, and nothing will be '
                .'charged without your agreement. If you decide not to subscribe, you can export your '
                ."data and close your account.\n\n"
                .'If you opened your account while an earlier version of these terms promised it a '
                .'free plan, you keep that free plan.',
            default => null,
        };

        return $body === null ? '' : "## Fees\n\n{$body}";
    }

    private static function governingLawSection(string $jurisdiction): string
    {
        if (trim($jurisdiction) === '') {
            return '';
        }

        return "## Governing law\n\nThese terms are governed by the laws of {$jurisdiction}, "
            .'without regard to its rules on conflicts of law. Any dispute about them will be '
            ."heard in the courts located in {$jurisdiction}, and you and the operator both agree "
            ."to those courts' jurisdiction.";
    }
}
