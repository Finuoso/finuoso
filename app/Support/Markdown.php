<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * How this app turns in-repo Markdown into HTML — the help corpus
 * (`resources/help`) and the legal pages (`resources/legal`), which are the two
 * bodies of prose that ship as files rather than as Blade.
 *
 * One definition rather than two, because the *options* are the interesting part
 * and they would not stay in step. `html_input: escape` even though every byte
 * of both corpora is in-repo: it costs nothing, and it means a document can
 * quote a snippet of HTML in prose without anyone having to notice that it would
 * otherwise have rendered.
 */
final class Markdown
{
    public static function render(string $body): string
    {
        return Str::markdown(trim($body), [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);
    }
}
