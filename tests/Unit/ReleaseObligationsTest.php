<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * What a release commit owes the self-hoster, checked by the version bump
 * itself. Some settings are deliberately kept out of `.env.selfhost.example`
 * and `docs/upgrade-notes.md` while the feature behind them is unfinished on
 * master, and a reminder written only in prose is one a release can miss. Each
 * obligation names the version that must carry it. Until `about.version`
 * reaches that version the case passes untouched; the release commit that
 * bumps it fails until the template has the key and that version's upgrade
 * section mentions it.
 *
 * Add an obligation when a feature gains a switch that is held back from the
 * template, and remove it once that release has shipped.
 */
class ReleaseObligationsTest extends TestCase
{
    /**
     * env key => [the version that must document it, why it waits].
     *
     * @var array<string, array{string, string}>
     */
    private const OBLIGATIONS = [
        'FINUOSO_MCP_ENABLED' => ['0.4.0', 'the MCP server is new in 0.4 (docs/mcp-rules.md)'],
        'FINUOSO_PROMPTS_ENABLED' => ['0.4.0', 'sign-in prompts are new in 0.4 (docs/prompt-rules.md)'],
        'FINUOSO_DIGEST_ENABLED' => ['0.4.0', 'the weekly digest is new in 0.4 (docs/prompt-rules.md)'],
        'FINUOSO_MODULES' => ['0.4.0', 'optional tools are new in 0.4 (docs/module-rules.md)'],
        'BANK_SYNC_PLAID' => ['0.5.0', 'the Plaid adapter is new in 0.5 (docs/bank-sync-rules.md, the Plaid adapter rule)'],
        'FINUOSO_SOURCE_URL' => ['0.4.0', 'the footer\'s Source Code link is new in 0.4 (docs/frontend-rules.md, the footer rule)'],
    ];

    public function test_a_release_documents_every_switch_held_back_for_it(): void
    {
        $this->assertFileExists(base_path('.env.selfhost.example'));
        $this->assertFileExists(base_path('docs/upgrade-notes.md'));

        $version = ltrim((string) config('finuoso.about.version'), 'v');
        $template = file_get_contents(base_path('.env.selfhost.example'));
        $notes = file_get_contents(base_path('docs/upgrade-notes.md'));

        foreach (self::OBLIGATIONS as $key => [$due, $why]) {
            if (version_compare($version, $due, '<')) {
                continue;
            }

            $this->assertMatchesRegularExpression(
                '/^#?\s*'.preg_quote($key, '/').'=/m',
                $template,
                "{$version} must add {$key} to .env.selfhost.example: {$why}.",
            );

            $section = $this->section($notes, $due);
            $this->assertNotNull($section, "docs/upgrade-notes.md needs a \"## {$due}\" section for {$key}: {$why}.");
            $this->assertStringContainsString($key, $section, "The {$due} section of docs/upgrade-notes.md must mention {$key}: {$why}.");
        }
    }

    /** The text of one `## <version>` section, or null when there is none. */
    private function section(string $notes, string $version): ?string
    {
        $pattern = '/^## '.preg_quote($version, '/').'\b.*?(?=^## |\z)/ms';

        return preg_match($pattern, $notes, $m) ? $m[0] : null;
    }
}
