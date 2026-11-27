<?php

namespace Tests\Unit;

use App\Support\Csv\CsvReader;
use PHPUnit\Framework\TestCase;

class CsvReaderTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function csvFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'finuoso-csv-');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }

    public function test_read_strips_bom_trims_headers_and_skips_blank_lines(): void
    {
        $path = $this->csvFile("\xEF\xBB\xBF Date ,Amount\n2026-03-01,-8.50\n\n \n2026-03-02,-42.00\n");

        $result = CsvReader::read($path);

        $this->assertSame(['Date', 'Amount'], $result['headers']);
        $this->assertSame([['2026-03-01', '-8.50'], ['2026-03-02', '-42.00']], $result['rows']);
    }

    public function test_read_caps_the_number_of_rows(): void
    {
        $path = $this->csvFile("A\n".str_repeat("1\n", 10));

        $this->assertCount(3, CsvReader::read($path, 3)['rows']);
    }

    public function test_read_returns_empty_for_an_empty_file(): void
    {
        $this->assertSame(['headers' => [], 'rows' => []], CsvReader::read($this->csvFile('')));
    }

    public function test_neutralize_formula_quotes_spreadsheet_triggers_only(): void
    {
        foreach (['=SUM(A1)', '+1+1', '-2+3', '@import', "\tx", "\rx"] as $payload) {
            $this->assertSame("'".$payload, CsvReader::neutralizeFormula($payload));
        }

        foreach (['', 'Groceries', "O'Brien", '(Adjusted)'] as $safe) {
            $this->assertSame($safe, CsvReader::neutralizeFormula($safe));
        }
    }

    public function test_parse_number_tolerates_spreadsheet_formatting(): void
    {
        $this->assertSame(1234.56, CsvReader::parseNumber(' $1,234.56 '));
        $this->assertSame(-40.0, CsvReader::parseNumber('(40.00)'));
        $this->assertSame(-8.5, CsvReader::parseNumber('-8.50'));
        $this->assertSame(0.0, CsvReader::parseNumber('0'));

        $this->assertNull(CsvReader::parseNumber(''));
        $this->assertNull(CsvReader::parseNumber('n/a'));
        $this->assertNull(CsvReader::parseNumber('$'));
    }

    public function test_parse_number_reads_a_trailing_minus(): void
    {
        // A common bank/mainframe convention, and an unrecognized null until now.
        $this->assertSame(-12.34, CsvReader::parseNumber('12.34-'));
        $this->assertSame(-1234.56, CsvReader::parseNumber('$1,234.56-'));
    }

    public function test_parse_number_refuses_what_it_cannot_read_unambiguously(): void
    {
        // Silent ~100x corruption: the space and the comma were both stripped and
        // this came back as 123456.0 in a file the user had no reason to doubt.
        $this->assertNull(CsvReader::parseNumber('1 234,56'));
        $this->assertNull(CsvReader::parseNumber('1,23'));

        // An unbalanced paren is a truncated cell, not a positive number — it
        // used to strip to +40.0, inverting the sign of the one notation that
        // exists to carry one.
        $this->assertNull(CsvReader::parseNumber('(40.00'));
        $this->assertNull(CsvReader::parseNumber('40.00)'));

        // Two negative markers is a contradiction, not a double negative.
        $this->assertNull(CsvReader::parseNumber('(40.00)-'));

        // Accepted cost of the comma guard: Indian-style grouping reads as
        // unparseable rather than as a number.
        $this->assertNull(CsvReader::parseNumber('12,34,567'));
    }
}
