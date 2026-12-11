<?php

namespace App\Support;

/**
 * Where the source of the running install can be read: the footer's and the
 * mail footer's "Source Code" link, and the About page's License card.
 *
 * The AGPL (section 13) owes everyone using a network copy an offer of the
 * source of *that* copy, so the link names a version rather than the
 * repository's front page. Three answers, first match wins:
 *
 *  - `about.source_url` (FINUOSO_SOURCE_URL): an operator running changed code
 *    points it at their own published source, since upstream's is not theirs;
 *  - `about.source_ref` (FINUOSO_SOURCE_REF): the tag or commit the image was
 *    built from, baked in by release.yml, so a `sha-` build of master links its
 *    own commit rather than the last release;
 *  - otherwise the `v<version>` tag, for a build that carries no ref (the dev
 *    stack, the demo snapshot, an image built by hand).
 */
final class SourceCode
{
    public const REPOSITORY = 'https://github.com/Finuoso/finuoso';

    public const LICENSE_URL = 'https://www.gnu.org/licenses/agpl-3.0.html';

    public static function url(): string
    {
        $own = trim((string) config('finuoso.about.source_url'));

        return $own !== '' ? $own : self::REPOSITORY.'/tree/'.rawurlencode(self::ref());
    }

    public static function ref(): string
    {
        $ref = trim((string) config('finuoso.about.source_ref'));

        return $ref !== '' ? $ref : 'v'.ltrim((string) config('finuoso.about.version'), 'v');
    }
}
