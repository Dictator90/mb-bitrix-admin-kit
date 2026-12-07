<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Tests\Export;

use MB\Bitrix\AdminKit\Export\ExportAction;
use MB\Bitrix\AdminKit\Export\ExportContext;
use MB\Bitrix\AdminKit\Export\ExporterInterface;
use MB\Bitrix\AdminKit\Export\ExportResult;
use MB\Bitrix\AdminKit\Export\SpreadsheetExporter;
use MB\Bitrix\AdminKit\Field\Hidden;
use MB\Bitrix\AdminKit\Field\Text;
use MB\Bitrix\AdminKit\Tests\Fixtures\ProductResource;
use MB\Bitrix\AdminKit\Tests\Fixtures\ProductTable;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class SpreadsheetExporterTest extends TestCase
{
    public function testItProtectsCsvFormulasAndPreservesOrdinaryText(): void
    {
        $result = (new SpreadsheetExporter(delimiter: ';'))->export([
            ['NAME' => '=1+1', 'PRICE' => '-15.25'],
            ['NAME' => "'ordinary quote", 'PRICE' => '0042'],
            ['NAME' => 'Name, "quoted"; text', 'PRICE' => '+1+1'],
        ], new ExportContext(new ProductResource(), fields: [
            Text::make('Name', 'NAME'),
            Text::make('Price', 'PRICE'),
        ]));

        self::assertTrue($result->isSuccess());
        self::assertSame(
            "\xEF\xBB\xBFName;Price\n'=1+1;-15.25\n\"'ordinary quote\";0042\n\"Name, \"\"quoted\"\"; text\";'+1+1\n",
            $result->content,
        );
    }

    public function testKnownExportedCsvCanRestoreLiteralLeadingApostrophes(): void
    {
        $result = (new SpreadsheetExporter())->export([
            ['NAME' => '=1+1'],
            ['NAME' => "'=1+1"],
            ['NAME' => "''=1+1"],
            ['NAME' => "' ordinary quote"],
            ['NAME' => ' -1+1'],
            ['NAME' => '+123'],
        ], new ExportContext(new ProductResource(), fields: [Text::make('Name', 'NAME')]));

        self::assertTrue($result->isSuccess());
        $lines = explode("\n", trim($result->content));
        $encoded = array_map(static fn (string $line): string => str_getcsv($line, ';', '"', '')[0], array_slice($lines, 1));
        self::assertSame(["'=1+1", "''=1+1", "'''=1+1", "' ordinary quote", "' -1+1", '+123'], $encoded);
        self::assertSame(
            ['=1+1', "'=1+1", "''=1+1", "' ordinary quote", ' -1+1', '+123'],
            array_map(SpreadsheetExporter::unescapeCsvCell(...), $encoded),
        );
    }

    public function testItExportsOnlyAllowedFieldsAndWritesFormulaLikeTextAsString(): void
    {
        $resource = new class () extends ProductResource {
            public function indexFields(): iterable
            {
                return [
                    Text::make('Code', 'CODE')->displayUsing(static fn (string $value): string => '00' . $value),
                    Text::make('Computed', 'COMPUTED')->computed(static fn (): string => '=1+1'),
                    Hidden::make('Hidden', 'HIDDEN'),
                    Text::make('Private', 'PRIVATE')->private(),
                ];
            }
        };
        $result = (new SpreadsheetExporter())->export(
            [['CODE' => '42', 'HIDDEN' => 'secret', 'PRIVATE' => 'secret']],
            new ExportContext($resource, format: 'xlsx'),
        );

        self::assertTrue($result->isSuccess());
        self::assertStringEndsWith('.xlsx', $result->filename);
        self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $result->contentType);

        $path = tempnam(sys_get_temp_dir(), 'adminkit-exporter-');
        self::assertIsString($path);
        file_put_contents($path, $result->content);
        $reader = new Reader();

        try {
            $reader->open($path);
            $rows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row;
                }
            }

            self::assertCount(2, $rows);
            self::assertSame(['Code', 'Computed'], $rows[0]->toArray());
            self::assertSame(['0042', '=1+1'], $rows[1]->toArray());

            $archive = new ZipArchive();
            self::assertTrue($archive->open($path));
            try {
                $sheetXml = $archive->getFromName('xl/worksheets/sheet1.xml');
                self::assertIsString($sheetXml);
                self::assertStringNotContainsString('<f', $sheetXml);
            } finally {
                $archive->close();
            }
        } finally {
            $reader->close();
            unlink($path);
        }
    }

    public function testExportActionOffersXlsxByDefaultAndHonorsCustomExporters(): void
    {
        ProductTable::reset();
        ProductTable::$rows = [['ID' => 1, 'NAME' => 'One']];
        $context = new ExportContext(new ProductResource(), selectedIds: [1], format: 'xlsx');

        $builtIn = ExportAction::make()->execute($context);
        self::assertTrue($builtIn->isSuccess());
        self::assertStringEndsWith('.xlsx', $builtIn->filename);

        $exporter = new class () implements ExporterInterface {
            public function supports(string $format): bool
            {
                return $format === 'xlsx';
            }

            public function export(iterable $rows, ExportContext $context): ExportResult
            {
                return ExportResult::success('custom export', 'custom.xlsx');
            }
        };

        self::assertSame('custom.xlsx', ExportAction::make()->exporter($exporter)->execute($context)->filename);
        self::assertSame('custom.xlsx', (new ExportAction(exporter: $exporter))->execute($context)->filename);
    }
}
