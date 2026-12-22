<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * CHANGELOG.md is the record of every release's notes, and `about.changelog` in
 * config/finuoso.php repeats the latest one for the release email. A release
 * commit writes both, so this fails the one that forgets either.
 */
class ChangelogTest extends TestCase
{
    public function test_the_config_holds_the_latest_release_and_its_notes_match(): void
    {
        $configured = config('finuoso.about.changelog');

        $this->assertCount(1, $configured, 'about.changelog holds the latest release only; older notes live in CHANGELOG.md.');
        $this->assertSame(['version', 'notes'], array_keys($configured[0]), 'An entry is a version and its notes, with no date.');

        $releases = $this->releases();
        $latest = array_key_first($releases);

        $this->assertSame($latest, $configured[0]['version'], 'CHANGELOG.md and about.changelog must name the same latest release.');
        $this->assertSame($releases[$latest], $configured[0]['notes'], "The {$latest} notes differ between CHANGELOG.md and about.changelog.");
    }

    public function test_a_released_version_has_its_section(): void
    {
        $version = ltrim((string) config('finuoso.about.version'), 'v');

        // Between releases the version is the next one with -dev on it, which has no notes yet.
        if (str_contains($version, '-')) {
            $this->assertArrayNotHasKey(strtok($version, '-'), $this->releases());
        } else {
            $this->assertArrayHasKey($version, $this->releases());
        }
    }

    public function test_releases_are_listed_newest_first_and_each_has_notes(): void
    {
        $releases = $this->releases();
        $sorted = array_keys($releases);
        usort($sorted, fn (string $a, string $b) => version_compare($b, $a));

        $this->assertSame($sorted, array_keys($releases));

        foreach ($releases as $version => $notes) {
            $this->assertNotEmpty($notes, "{$version} has no notes.");
        }
    }

    /**
     * Every `## X.Y.Z` section's bullets, keyed by version, in file order.
     *
     * @return array<string, list<string>>
     */
    private function releases(): array
    {
        $text = file_get_contents(base_path('CHANGELOG.md'));
        preg_match_all('/^## (\d+\.\d+\.\d+)$(.*?)(?=^## |\z)/ms', $text, $sections, PREG_SET_ORDER);

        $releases = [];

        foreach ($sections as [, $version, $body]) {
            $this->assertArrayNotHasKey($version, $releases, "CHANGELOG.md lists {$version} twice.");
            preg_match_all('/^- (.+)$/m', $body, $notes);
            $releases[$version] = $notes[1];
        }

        return $releases;
    }
}
