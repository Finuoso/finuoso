<?php

namespace App\Http\Controllers;

use App\Help\HelpCategory;
use App\Help\HelpRegistry;
use App\Help\HelpTopic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The documentation: what a thing is, why it exists, and what to do about it.
 *
 * One route serves two surfaces, which is the difference from ExplainController.
 * A figure has no home outside the card it sits on, so /explain/{key} is
 * JSON-only; documentation has to be linkable, bookmarkable and printable, so
 * /help/{key} answers with a page — and with JSON when the modal asks, over the
 * app's existing Accept-header convention. Two routes for one topic would mean
 * two URLs for one thing and a choice about which one a link should carry.
 */
class HelpController extends Controller
{
    /**
     * The chapters, one card each. The index used to list every topic on one
     * page, which read as a table of contents to scroll rather than somewhere
     * to start; the topics now live on their chapter's page.
     */
    public function index(Request $request, HelpRegistry $registry): View
    {
        return view('help.index', [
            'sections' => $registry->byCategory(),
            'popout' => $this->popout($request),
        ]);
    }

    /**
     * One chapter's page — the layout the retired /import hub had, which is
     * where it came from: the chapter's overview as the lead-in, its topics as
     * rows, and any grouped siblings as a grid of names.
     */
    public function chapter(Request $request, HelpRegistry $registry, HelpCategory $chapter): View
    {
        $layout = $registry->chapter($chapter);

        abort_if($layout === null, 404);

        return view('help.chapter', [
            'chapter' => $chapter,
            'contents' => $registry->byCategory(),
            'popout' => $this->popout($request),
        ] + $layout);
    }

    /**
     * Help, opened from the account menu on the page with this route name.
     *
     * The topic that page claims (HelpRegistry::forPage()), so the reader starts
     * on the article about what is in front of them rather than on the shelf of
     * chapters — and the shelf when no topic claims it, which is every help page
     * itself as well as the pages nothing has been written about yet.
     *
     * Resolved here, on the click, rather than while the navbar renders: the
     * navbar is on every page and the registry parses and renders the whole
     * corpus. A redirect, so the reader lands on the topic's one URL. Nothing
     * about the page is trusted: an unknown name simply claims nothing.
     */
    public function forPage(HelpRegistry $registry, string $page): RedirectResponse
    {
        $topic = $registry->forPage($page);

        return $topic === null
            ? redirect()->route('help.index')
            : redirect()->route('help.show', $topic->key);
    }

    public function show(Request $request, HelpRegistry $registry, string $key): View|JsonResponse
    {
        // all(), not a filtered view: a help topic is prose about the product
        // rather than a view of the user's data, so nothing here is withheld.
        // See the note in HelpRegistry for why this departs from the explain and
        // guidance registries, which do filter.
        $topics = $registry->all();

        abort_unless(isset($topics[$key]), 404);

        $topic = $topics[$key];
        $related = $this->related($topic, $topics);

        if ($request->wantsJson()) {
            return response()->json($topic->toArray() + ['related' => $related]);
        }

        return view('help.show', [
            'topic' => $topic,
            'related' => $related,
            'contents' => $registry->byCategory($topics),
            'popout' => $this->popout($request),
        ]);
    }

    /**
     * Whether this page is being drawn into the pop-out window — the same page
     * without the navbar and the chrome around it. A query parameter rather
     * than anything remembered, so the server can leave the navbar out of the
     * HTML instead of a script hiding it after paint; resources/js/help-popout.js
     * carries the parameter onto every help link inside the window. See
     * docs/help-rules.md.
     */
    private function popout(Request $request): bool
    {
        return $request->boolean('popout');
    }

    /**
     * Sibling topics, resolved to something a link can be drawn from.
     *
     * An unknown key is dropped rather than rendered as a link that would 404 —
     * the same thing ExplainController::related() does, and worth keeping even
     * with nothing filtered today: `related` is hand-written frontmatter, and a
     * renamed topic would otherwise leave a dead link on every article naming it.
     * HelpRegistryTest is the earlier line of defence.
     *
     * @param  array<string, HelpTopic>  $topics
     * @return list<array{key: string, title: string, url: string}>
     */
    private function related(HelpTopic $topic, array $topics): array
    {
        $related = [];

        foreach ($topic->related as $key) {
            if ($key === $topic->key || ! isset($topics[$key])) {
                continue;
            }

            $related[] = [
                'key' => $key,
                'title' => $topics[$key]->title,
                'url' => route('help.show', $key),
            ];
        }

        return $related;
    }
}
