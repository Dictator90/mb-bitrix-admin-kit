<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Tests\Import;

use DomainException;
use MB\Bitrix\AdminKit\Import\SpreadsheetReader;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class SpreadsheetReaderTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'adminkit-reader-');
        self::assertIsString($path);
        $this->path = $path;
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    #[DataProvider('csvDelimiters')]
    public function testItReadsDuplicateCsvHeadersAndExactCellText(string $delimiter): void
    {
        file_put_contents(
            $this->path,
            "\xEF\xBB\xBF\"Название\"{$delimiter}Название{$delimiter}Остаток\r\n"
            . "001{$delimiter}\" first; second, third\nnext \"{$delimiter}0\r\n"
            . "'=1+1{$delimiter}\"C:\\folder\\file\"\r\n",
        );

        self::assertSame([
            'headers' => ['Название', 'Название', 'Остаток'],
            'rows' => [
                ['001', " first; second, third\nnext ", '0'],
                ["'=1+1", 'C:\\folder\\file', ''],
            ],
        ], (new SpreadsheetReader())->read($this->path, 'csv'));
    }

    public static function csvDelimiters(): iterable
    {
        yield 'comma' => [','];
        yield 'semicolon' => [';'];
    }

    public function testItRejectsCsvWithMoreNonemptyDataRowsThanTheLimit(): void
    {
        file_put_contents($this->path, "Name\n\nOne\nTwo\n");
        $this->expectException(DomainException::class);

        (new SpreadsheetReader())->read($this->path, 'csv', maxRows: 1);
    }

    public function testItRejectsCsvWithOnlyHeaders(): void
    {
        file_put_contents($this->path, "Name\n\n");
        $this->expectException(DomainException::class);

        (new SpreadsheetReader())->read($this->path, 'csv');
    }

    public function testItRejectsAnUnterminatedQuotedCsvCell(): void
    {
        file_put_contents($this->path, "Name;Quantity\n\"Unfinished;1\n");
        $this->expectException(DomainException::class);

        (new SpreadsheetReader())->read($this->path, 'csv');
    }

    public function testItReadsOnlyTheFirstWorksheetAndKeepsFormulasAsText(): void
    {
        $writer = new Writer();
        $writer->openToFile($this->path);
        $writer->addRow(Row::fromValues(['Code', 'Code', 'Total']));
        $writer->addRow(new Row([new StringCell('0002', null), new StringCell('=2+2', null), new FormulaCell('=1+1', null)]));
        $writer->addRow(Row::fromValues(['0010', 0]));
        $writer->addNewSheetAndMakeItCurrent();
        $writer->addRow(Row::fromValues(['Unrelated']));
        $writer->close();

        self::assertSame([
            'headers' => ['Code', 'Code', 'Total'],
            'rows' => [['0002', '=2+2', '=1+1'], ['0010', '0', '']],
        ], (new SpreadsheetReader())->read($this->path, 'xlsx', maxRows: 2));
    }

    public function testItRejectsACorruptXlsxWithoutExposingThePath(): void
    {
        file_put_contents($this->path, "\x50\x4B\x03\x04broken");

        try {
            (new SpreadsheetReader())->read($this->path, 'xlsx');
            self::fail('Corrupt XLSX was accepted.');
        } catch (DomainException $exception) {
            self::assertStringNotContainsString($this->path, $exception->getMessage());
        }
    }

    public function testItRejectsAnOversizedXlsxArchiveEntryBeforeOpeningTheWorkbook(): void
    {
        $archive = new ZipArchive();
        self::assertTrue($archive->open($this->path, ZipArchive::OVERWRITE));
        $archive->addFromString('xl/worksheets/sheet1.xml', str_repeat(' ', 17 * 1024 * 1024));
        $archive->close();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('too large');

        (new SpreadsheetReader())->read($this->path, 'xlsx');
    }
}
