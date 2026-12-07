<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Export;

use InvalidArgumentException;
use MB\Bitrix\AdminKit\Contracts\Field\FieldContract;
use MB\Bitrix\AdminKit\Support\AdminString;
use MB\Bitrix\AdminKit\Support\LocalizedMessage;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Throwable;

final class SpreadsheetExporter implements ExporterInterface
{
    public function __construct(private readonly string $delimiter = ';')
    {
        if (strlen($delimiter) !== 1 || str_contains("\"\r\n\0", $delimiter)) {
            throw new InvalidArgumentException('A CSV delimiter must be one byte and cannot be a quote, line break, or NUL.');
        }
    }

    public function supports(string $format): bool
    {
        return in_array(strtolower($format), ['csv', 'xlsx'], true);
    }

    /**
     * Reverses CSV formula protection for values known to come from this exporter.
     * Importers of arbitrary CSV files must preserve the original input instead.
     */
    public static function unescapeCsvCell(string $value): string
    {
        return str_starts_with($value, "'") && self::needsCsvProtection(ltrim($value, "'"))
            ? substr($value, 1)
            : $value;
    }

    /** @param iterable<mixed> $rows */
    public function export(iterable $rows, ExportContext $context): ExportResult
    {
        $format = strtolower($context->format);
        if (!$this->supports($format)) {
            return $this->failure('UNSUPPORTED_FORMAT', 'Unsupported export format.');
        }

        $fields = SpreadsheetRows::fields($context);
        if ($fields === []) {
            return $this->failure('NO_FIELDS', 'No exportable fields configured.');
        }

        $lines = $this->lines($rows, $fields, $context);
        $content = $format === 'csv' ? $this->csv($lines) : $this->xlsx($lines);
        if ($content === null) {
            return $this->failure('WRITE_FAILED', 'Unable to create the export file.');
        }

        return ExportResult::success(
            $content,
            AdminString::safeKey($context->resource::getId() . '-' . date('Y-m-d-His')) . '.' . $format,
            $format === 'csv'
                ? 'text/csv; charset=UTF-8'
                : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        );
    }

    /**
     * @param iterable<mixed> $rows
     * @param list<FieldContract> $fields
     * @return iterable<list<string>>
     */
    private function lines(iterable $rows, array $fields, ExportContext $context): iterable
    {
        yield array_map(static fn (FieldContract $field): string => $field->getLabel(), $fields);
        yield from SpreadsheetRows::values($rows, $fields, $context);
    }

    /** @param iterable<list<string>> $lines */
    private function csv(iterable $lines): ?string
    {
        $handle = @fopen('php://temp', 'r+');
        if ($handle === false) {
            return null;
        }

        try {
            if (fwrite($handle, "\xEF\xBB\xBF") !== 3) {
                return null;
            }

            foreach ($lines as $line) {
                $safe = array_map(self::escapeCsvCell(...), $line);
                if (fputcsv($handle, $safe, $this->delimiter, '"', '') === false) {
                    return null;
                }
            }

            rewind($handle);
            $content = stream_get_contents($handle);

            return $content === false ? null : $content;
        } finally {
            fclose($handle);
        }
    }

    /** @param iterable<list<string>> $lines */
    private function xlsx(iterable $lines): ?string
    {
        $path = @tempnam(sys_get_temp_dir(), 'mb-adminkit-xlsx-');
        if ($path === false) {
            return null;
        }

        try {
            $writer = new Writer();
            $writer->openToFile($path);
            try {
                foreach ($lines as $line) {
                    $writer->addRow(new Row(array_map(static fn (string $value): StringCell => new StringCell($value, null), $line)));
                }
            } finally {
                $writer->close();
            }

            $content = @file_get_contents($path);

            return $content === false || $content === '' ? null : $content;
        } catch (Throwable) {
            return null;
        } finally {
            unlink($path);
        }
    }

    private function failure(string $key, string $fallback): ExportResult
    {
        return ExportResult::failure(LocalizedMessage::get(__FILE__, 'MB_ADMIN_KIT_SPREADSHEET_EXPORT_' . $key, $fallback));
    }

    private static function escapeCsvCell(string $value): string
    {
        // Quote an existing apostrophe run only when it would be ambiguous on decode.
        return self::needsCsvProtection(ltrim($value, "'")) ? "'" . $value : $value;
    }

    private static function needsCsvProtection(string $value): bool
    {
        // Keep ordinary signed numbers usable as numbers in spreadsheet applications.
        if (preg_match('/\A[+-](?:[0-9]+(?:[.,][0-9]+)?|[.,][0-9]+)(?:[eE][+-]?[0-9]+)?\z/', $value) === 1) {
            return false;
        }

        return preg_match('/\A[\t\r\n]|\A[\p{Z}\p{Cc}\p{Cf}]*[=+@\-＝＋＠－]/u', $value) === 1
            || preg_match('/\A[\x00-\x20]*[=+@\-]/', $value) === 1;
    }
}
