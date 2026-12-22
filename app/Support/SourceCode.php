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
 *
 * Between releases the version is the next one with `-dev` on it (the version
 * rule in config/finuoso.php's About block), and no `v0.5.0-dev` tag exists, so
 * a refless build of unreleased code links the repository itself rather than a
 * 404. An image of that code always carries its commit as the ref.
 */
final class SourceCode
{
    public const REPOSITORY = 'https://github.com/Finuoso/finuoso';

    /**
     * The release notes About links. On master rather than the running tag, so it
     * resolves for every build, and safe there because CHANGELOG.md gains a
     * version only when that version is released. Not the GitHub Releases page,
     * whose notes carry an operator's upgrade commands.
     */
    public const CHANGELOG_URL = self::REPOSITORY.'/blob/master/CHANGELOG.md';

    public const LICENSE_URL = 'https://www.gnu.org/licenses/agpl-3.0.html';

    public static function url(): string
    {
        $own = trim((string) config('finuoso.about.source_url'));

        if ($own !== '') {
            return $own;
        }

        $ref = self::ref();

        return $ref !== null ? self::REPOSITORY.'/tree/'.rawurlencode($ref) : self::REPOSITORY;
    }

    /** The tag or commit to link, or null for unreleased code built without one. */
    public static function ref(): ?string
    {
        $ref = trim((string) config('finuoso.about.source_ref'));

        if ($ref !== '') {
            return $ref;
        }

        $version = ltrim((string) config('finuoso.about.version'), 'v');

        return str_contains($version, '-') ? null : 'v'.$version;
    }
}
