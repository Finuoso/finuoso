<?php

namespace Tests\Unit;

use App\Support\ImportLayoutSignature;
use PHPUnit\Framework\TestCase;

class ImportLayoutSignatureTest extends TestCase
{
    public function test_the_same_header_row_signs_the_same(): void
    {
        $this->assertSame(
            ImportLayoutSignature::of(['Date', 'Description', 'Amount']),
            ImportLayoutSignature::of(['Date', 'Description', 'Amount']),
        );
    }

    /**
     * The differences that fold are the ones the same export picks up on its way
     * through a spreadsheet.
     */
    public function test_case_and_whitespace_fold(): void
    {
        $signature = ImportLayoutSignature::of(['Posted Date', 'Description', 'Amount']);

        $this->assertSame($signature, ImportLayoutSignature::of(['POSTED DATE', 'description', 'AmOuNt']));
        $this->assertSame($signature, ImportLayoutSignature::of([' Posted Date ', 'Description', 'Amount ']));
        // A run of interior whitespace collapses to one space; it does not
        // vanish, so "Des cription" stays a different heading from
        // "Description". What this fixes is the double space and the
        // non-breaking space a spreadsheet leaves behind.
        $this->assertSame($signature, ImportLayoutSignature::of(['Posted   Date', 'Description', 'Amount']));
        $this->assertSame($signature, ImportLayoutSignature::of(["Posted\u{a0}Date", 'Description', 'Amount']));
        $this->assertNotSame($signature, ImportLayoutSignature::of(['PostedDate', 'Description', 'Amount']));
    }

    /**
     * The differences that must not fold are the ones that move a column index,
     * since that is what a stored layout is made of.
     */
    public function test_order_and_column_count_do_not_fold(): void
    {
        $signature = ImportLayoutSignature::of(['Date', 'Description', 'Amount']);

        $this->assertNotSame($signature, ImportLayoutSignature::of(['Description', 'Date', 'Amount']));
        $this->assertNotSame($signature, ImportLayoutSignature::of(['Date', 'Description', 'Amount', 'Balance']));
        $this->assertNotSame($signature, ImportLayoutSignature::of(['Date', 'Description']));
        $this->assertNotSame($signature, ImportLayoutSignature::of(['Date', 'Payee', 'Amount']));
    }

    /**
     * An empty cell is still a column, so a file that names one and a file that
     * leaves it blank are two shapes.
     */
    public function test_a_blank_heading_is_still_a_column(): void
    {
        $this->assertNotSame(
            ImportLayoutSignature::of(['Date', '', 'Amount']),
            ImportLayoutSignature::of(['Date', 'Amount']),
        );
    }
}
