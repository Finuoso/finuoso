<?php

namespace App\Http\Controllers;

use App\Support\Markdown;
use Illuminate\View\View;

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

        return view('legal.show', [
            'title' => self::DOCUMENTS[$document],
            // The file's own `# Heading` is the page's heading, so the layout
            // must not print a second one above it.
            'body' => Markdown::render($this->resolve(file_get_contents($path))),
            'updated' => \Carbon\CarbonImmutable::createFromTimestamp(filemtime($path)),
        ]);
    }

    /**
     * Fill the two placeholders these documents carry.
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
                ."address to use for a question about this policy, for a copy of your data, or "
                ."to have your account removed when you cannot sign in to do it yourself."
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
        ]);
    }
}
