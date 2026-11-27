<?php

namespace Tests\Unit;

use App\Enums\AccountType;
use App\Support\Qif\QifRecord;
use App\Support\Qif\QifSplit;
use App\Support\Qif\QifWriter;
use Tests\TestCase;

class QifWriterTest extends TestCase
{
    public function test_a_plain_record_writes_the_expected_fields_in_order(): void
    {
        $fields = QifWriter::fields(new QifRecord(
            date: '2026-01-03',
            amount: '-40.00',
            payee: 'Whole Foods',
            memo: 'Weekly shop',
            cleared: true,
            category: 'Food:Groceries',
        ));

        $this->assertSame([
            'D01/03/2026',
            'T-40.00',
            'PWhole Foods',
            'MWeekly shop',
            'C*',
            'LFood:Groceries',
        ], $fields);
    }

    public function test_an_uncleared_record_writes_no_c_line(): void
    {
        $fields = QifWriter::fields(new QifRecord(date: '2026-01-03', amount: '-40.00', cleared: false));

        $this->assertNotContains('C*', $fields);
    }

    public function test_a_transfer_takes_the_l_line_in_brackets(): void
    {
        $fields = QifWriter::fields(new QifRecord(
            date: '2026-02-01',
            amount: '-500.00',
            payee: 'Transfer to Savings',
            category: 'Should be ignored',
            transfer: 'Savings',
        ));

        $this->assertContains('L[Savings]', $fields);
        $this->assertNotContains('LShould be ignored', $fields);
    }

    public function test_splits_write_s_e_and_dollar_lines_and_suppress_the_l_line(): void
    {
        $fields = QifWriter::fields(new QifRecord(
            date: '2026-01-03',
            amount: '-40.00',
            category: 'Stale',
            splits: [
                new QifSplit(amount: '-30.00', category: 'Food:Groceries', memo: 'Produce'),
                new QifSplit(amount: '-10.00', category: 'Home:Household'),
            ],
        ));

        $this->assertSame([
            'D01/03/2026',
            'T-40.00',
            'SFood:Groceries',
            'EProduce',
            '$-30.00',
            'SHome:Household',
            '$-10.00',
        ], $fields);
    }

    public function test_newlines_are_flattened_because_qif_has_no_escaping(): void
    {
        $this->assertSame('two lines one memo', QifWriter::flatten("two lines\n\tone memo"));
        $this->assertSame('spaced out', QifWriter::flatten("  spaced   out  "));
    }

    public function test_the_stream_carries_the_type_header_no_bom_and_a_terminator(): void
    {
        $response = QifWriter::download('ledger.qif', 'CCard', [
            new QifRecord(date: '2026-01-03', amount: '-40.00', payee: 'Cafe'),
        ]);

        ob_start();
        $response->sendContent();
        $body = ob_get_clean();

        $this->assertStringStartsWith('!Type:CCard', $body);
        $this->assertStringNotContainsString("\xEF\xBB\xBF", $body);
        $this->assertStringEndsWith("^\r\n", $body);
        $this->assertSame("!Type:CCard\r\nD01/03/2026\r\nT-40.00\r\nPCafe\r\n^\r\n", $body);
    }

    public function test_every_account_type_maps_to_a_qif_type(): void
    {
        $this->assertSame('Bank', AccountType::Checking->qifType());
        $this->assertSame('Bank', AccountType::Savings->qifType());
        $this->assertSame('CCard', AccountType::CreditCard->qifType());
        $this->assertSame('Cash', AccountType::Cash->qifType());
        // Not Invst: a QIF investment record demands an action and a security,
        // and a Finuoso transaction is a plain dated cash movement.
        $this->assertSame('Oth A', AccountType::Investment->qifType());
        $this->assertSame('Oth A', AccountType::Other->qifType());
    }
}
