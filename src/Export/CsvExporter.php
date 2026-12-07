<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Export;

use MB\Bitrix\AdminKit\Contracts\Field\FieldContract;
use MB\Bitrix\AdminKit\Support\AdminCollection;
use MB\Bitrix\AdminKit\Support\AdminString;

final class CsvExporter implements ExporterInterface
{
    public function __construct(
        private readonly string $delimiter = ',',
        private readonly string $enclosure = '"',
        private readonly string $escape = '\\',
        private readonly bool $withBom = true,
    ) {
    }

    public function supports(string $format): bool
    {
        return strtolower($format) === 'csv';
    }

    public function export(iterable $rows, ExportContext $context): ExportResult
    {
        $fields = SpreadsheetRows::fields($context);
        if ($fields === []) {
            return ExportResult::failure('No exportable fields configured.');
        }

        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return ExportResult::failure('Unable to create CSV buffer.');
        }

        if ($this->withBom) {
            fwrite($handle, "\xEF\xBB\xBF");
        }

        fputcsv(
            $handle,
            array_map(static fn (FieldContract $field): string => $field->getLabel(), $fields),
            $this->delimiter,
            $this->enclosure,
            $this->escape,
        );

        foreach (SpreadsheetRows::values(AdminCollection::make($rows)->all(), $fields, $context) as $line) {
            fputcsv($handle, $line, $this->delimiter, $this->enclosure, $this->escape);
        }

        rewind($handle);
        $content = (string)stream_get_contents($handle);
        fclose($handle);

        return ExportResult::success(
            $content,
            AdminString::safeKey($context->resource::getId() . '-' . date('Y-m-d-His')) . '.csv',
        );
    }
}
