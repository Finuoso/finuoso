<?php

namespace Tests\Unit;

use App\Wizards\Carry;
use App\Wizards\WizardSequence;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/** The shared wizard engine (docs/wizard-rules.md). */
class WizardSequenceTest extends TestCase
{
    private function sequence(): WizardSequence
    {
        return WizardSequence::of([
            ['payload' => 'a', 'label' => 'apples'],
            ['payload' => 'b', 'label' => 'bananas'],
        ]);
    }

    public function test_an_intro_the_middle_steps_and_a_review(): void
    {
        $steps = $this->sequence();

        $this->assertTrue($steps->first()->isIntro());
        $this->assertSame('a', $steps->at(1)->payload());
        $this->assertSame('b', $steps->at(2)->payload());
        $this->assertTrue($steps->at(3)->isReview());
        $this->assertNull($steps->at(3)->payload());
        $this->assertSame(['a', 'b'], $steps->payloads());
    }

    public function test_an_out_of_range_step_clamps_rather_than_failing(): void
    {
        $this->assertTrue($this->sequence()->at(-4)->isIntro());
        $this->assertTrue($this->sequence()->at(99)->isReview());
        $this->assertTrue($this->sequence()->first()->previous()->isIntro());
        $this->assertTrue($this->sequence()->at(3)->next()->isReview());
    }

    public function test_the_step_a_post_asks_for(): void
    {
        $this->assertSame(2, $this->sequence()->fromRequest(Request::create('/', 'POST', ['step' => '2']))->index);
        $this->assertSame(0, $this->sequence()->fromRequest(Request::create('/', 'POST'))->index);
    }

    public function test_progress_counts_every_screen_including_the_intro_and_review(): void
    {
        $step = $this->sequence()->at(1);

        $this->assertSame(2, $step->number());
        $this->assertSame(4, $step->total());
        $this->assertSame(50, $step->percent());
        $this->assertSame(100, $this->sequence()->at(3)->percent());
    }

    public function test_the_next_button_names_the_screen_it_leads_to(): void
    {
        $this->assertSame('Next: apples', $this->sequence()->first()->nextLabel());
        $this->assertSame('Next: bananas', $this->sequence()->at(1)->nextLabel());
        $this->assertSame('Review', $this->sequence()->at(2)->nextLabel());
    }

    public function test_a_flow_with_no_middle_steps_goes_from_intro_to_review(): void
    {
        $steps = WizardSequence::of([]);

        $this->assertTrue($steps->first()->next()->isReview());
        $this->assertSame('Review', $steps->first()->nextLabel());
    }

    public function test_carry_flattens_nested_state_into_field_names_keeping_keys(): void
    {
        $this->assertSame([
            'rows[7][choice]' => 'own',
            'rows[7][amount]' => '12.5',
            'rows[9][choice]' => 'budget',
            'rows[9][amount]' => '',
        ], Carry::fields('rows', [
            7 => ['choice' => 'own', 'amount' => 12.5],
            9 => ['choice' => 'budget', 'amount' => null],
        ]));
    }
}
