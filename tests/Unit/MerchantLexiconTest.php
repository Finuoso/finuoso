<?php

namespace Tests\Unit;

use App\Enums\MerchantLabel;
use App\Support\Data\MerchantLexicon;
use App\Support\MerchantNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * The bundled table is generated, so what is worth pinning is not its contents
 * but the invariants a regenerated one could break.
 */
class MerchantLexiconTest extends TestCase
{
    /**
     * @return array<string, string>
     */
    private function phrases(): array
    {
        $reflection = new \ReflectionClass(MerchantLexicon::class);

        return $reflection->getConstant('PHRASES');
    }

    public function test_every_entry_names_a_real_label(): void
    {
        foreach ($this->phrases() as $phrase => $label) {
            $this->assertNotNull(
                MerchantLabel::tryFrom($label),
                "\"{$phrase}\" is filed under \"{$label}\", which is not one of the seventeen.",
            );
        }
    }

    public function test_every_key_is_already_normalized(): void
    {
        // A key the normalizer would rewrite can never be looked up, because
        // lookup() is only ever reached through candidates(). It would sit in
        // the table doing nothing, and nothing would say so.
        foreach (array_keys($this->phrases()) as $phrase) {
            $this->assertSame($phrase, MerchantNormalizer::key($phrase), "\"{$phrase}\" is not in normalized form.");
        }
    }

    public function test_it_carries_its_provenance(): void
    {
        // The dataset is MIT-licensed, which permits redistribution *with*
        // attribution — so this is a license condition, not a courtesy.
        $source = MerchantLexicon::source();
        $this->assertStringContainsString('MIT', $source);
        $this->assertStringContainsString('DoDataThings', $source);
        $this->assertStringContainsString('synthetic', $source);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}$/', MerchantLexicon::asOf());
    }

    public function test_count_agrees_with_the_table(): void
    {
        $this->assertSame(count($this->phrases()), MerchantLexicon::count());
    }

    public function test_it_recognises_a_few_merchants_it_should(): void
    {
        $this->assertSame('Groceries', MerchantLexicon::lookup('publix'));
        $this->assertSame('Travel', MerchantLexicon::lookup('airbnb'));
        $this->assertNull(MerchantLexicon::lookup('bryans corner shop'));
    }
}
