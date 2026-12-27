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
 *
 * **They are the operator's agreement with their users, not Finuoso's.** So the
 * bundled text holds what is true of the software on any server, and what one
 * operator promises (a price, their backups, the companies they use) comes from
 * files of their own in `about.legal_path`. See the legal pages rule in
 * docs/help-rules.md before adding a sentence to either document.
 */
class LegalController extends Controller
{
    private const DOCUMENTS = [
        'privacy' => 'Privacy policy',
        'terms' => 'Terms of service',
    ];

    /** The sections an operator may write, by the document each belongs to: `<name>.md` in `about.legal_path`. */
    private const OPERATOR_SECTIONS = [
        'privacy' => ['hosting'],
        'terms' => ['fees'],
    ];

    public function show(string $document): View
    {
        abort_unless(isset(self::DOCUMENTS[$document]), 404);

        $path = resource_path("legal/{$document}.md");

        abort_unless(is_file($path), 404);

        [$updated, $markdown] = self::split($path, file_get_contents($path));

        // An operator's own section is part of the page, so the page is as new
        // as the newest of them.
        $own = [];
        foreach (self::OPERATOR_SECTIONS[$document] as $name) {
            if ($section = self::operatorSection($name)) {
                [$stated, $own[$name]] = $section;
                $updated = $updated->max($stated);
            }
        }

        return view('legal.show', [
            'title' => self::DOCUMENTS[$document],
            // The file's own `# Heading` is the page's heading, so the layout
            // must not print a second one above it.
            'body' => Markdown::render($this->resolve($markdown, $own)),
            'updated' => $updated,
        ]);
    }

    /**
     * One section in the operator's own words, or null where they wrote none.
     *
     * A configured directory that is not there is refused rather than read as
     * "nothing written": a mount left out of a deploy would otherwise drop the
     * operator's promises from the page with nothing to say so.
     *
     * @return array{0: CarbonImmutable, 1: string}|null
     */
    private static function operatorSection(string $name): ?array
    {
        $directory = rtrim((string) config('finuoso.about.legal_path'), '/');

        if ($directory === '') {
            return null;
        }

        if (! is_dir($directory)) {
            throw new RuntimeException("FINUOSO_LEGAL_PATH names {$directory}, which is not a directory this container can see.");
        }

        $path = "{$directory}/{$name}.md";

        return is_file($path) ? self::split($path, (string) file_get_contents($path)) : null;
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
    public static function split(string $path, string $raw): array
    {
        if (! preg_match('/\A---\R(.*?)\R---\R/s', $raw, $block)
            || ! preg_match('/^updated:\s*(\d{4}-\d{2}-\d{2})\s*$/m', $block[1], $date)) {
            throw new RuntimeException("{$path} must open with a --- block stating `updated: YYYY-MM-DD`.");
        }

        return [CarbonImmutable::createFromFormat('!Y-m-d', $date[1]), substr($raw, strlen($block[0]))];
    }

    /**
     * Fill the placeholders these documents carry.
     *
     * `{{fees}}` and `{{governing_law}}` are whole sections of the terms, absent
     * until the operator states them: the fees in their own `fees.md` or one of
     * the presets in `about.fees`, the law in `about.governing_law`. They are
     * the operator's commitments rather than the software's, so the public text
     * cannot make them on anybody's behalf.
     *
     * `{{hosting}}` is how this one server is run, from the operator's own
     * `hosting.md`. Without it the policy says nobody has described that, for
     * the `{{support}}` reason below.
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
     *
     * @param  array<string, string>  $own  the operator's sections, by name
     */
    private function resolve(string $markdown, array $own): string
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
            '{{hosting}}' => trim($own['hosting'] ?? '_The operator has not described how this server is '
                .'run: which companies host it, deliver its email or store its backups, and how long '
                .'logs and backups are kept. Ask them if you want to know._'),
            '{{fees}}' => isset($own['fees'])
                ? "## Fees\n\n".trim($own['fees'])
                : self::feesSection((string) config('finuoso.about.fees')),
            '{{governing_law}}' => self::governingLawSection((string) config('finuoso.about.governing_law')),
        ]);
    }

    /**
     * The presets. **Not** where a new one goes: an operator's own terms are
     * their own file, and these two stay for the installs already using them.
     */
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
