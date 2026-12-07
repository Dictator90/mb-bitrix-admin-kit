<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Import;

use DateInterval;
use DateTimeInterface;
use DomainException;
use MB\Bitrix\AdminKit\Support\LocalizedMessage;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;
use XMLReader;
use ZipArchive;

final class SpreadsheetReader
{
    private const MAX_FILE_BYTES = 16 * 1024 * 1024;
    private const MAX_ARCHIVE_BYTES = 64 * 1024 * 1024;
    private const MAX_XLSX_ENTRIES = 512;
    private const MAX_COLUMNS = 1024;
    private const MAX_CELLS = 250_000;
    private const MAX_TEXT_BYTES = 16 * 1024 * 1024;

    /** @return array{headers: list<string>, rows: list<list<string>>} */
    public function read(string $path, string $format, int $maxRows = 1000): array
    {
        $format = strtolower($format);
        if (!in_array($format, ['csv', 'xlsx'], true)) {
            throw $this->error('FORMAT', 'Select a CSV or XLSX file.');
        }

        $size = is_file($path) && is_readable($path) ? @filesize($path) : false;
        if ($size === false) {
            throw $this->invalid();
        }
        if ($size === 0) {
            throw $this->empty();
        }
        if ($size > self::MAX_FILE_BYTES) {
            throw $this->tooLarge();
        }

        try {
            return $this->collect($format === 'csv' ? $this->csv($path) : $this->xlsx($path), $maxRows);
        } catch (DomainException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->invalid($exception);
        }
    }

    /**
     * @param iterable<list<string>> $lines
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    private function collect(iterable $lines, int $maxRows): array
    {
        $headers = [];
        $rows = [];
        $width = 0;
        $textBytes = 0;

        foreach ($lines as $line) {
            if (count($line) > self::MAX_COLUMNS) {
                throw $this->tooLarge();
            }

            $hasValue = false;
            foreach ($line as $value) {
                $hasValue = $hasValue || trim($value) !== '';
                $textBytes += strlen($value);
            }
            if ($textBytes > self::MAX_TEXT_BYTES) {
                throw $this->tooLarge();
            }
            if (!$hasValue) {
                continue;
            }

            $width = max($width, count($line));
            if ($headers === []) {
                $headers = $line;
                continue;
            }

            if (count($rows) >= $maxRows) {
                throw $this->error('ROWS', 'Too many rows to import. Maximum: #MAX#.', ['#MAX#' => (string)$maxRows]);
            }
            if ((count($rows) + 2) * $width > self::MAX_CELLS) {
                throw $this->tooLarge();
            }

            $rows[] = $line;
        }

        if ($rows === []) {
            throw $this->empty();
        }

        return [
            'headers' => array_pad($headers, $width, ''),
            'rows' => array_map(static fn (array $row): array => array_pad($row, $width, ''), $rows),
        ];
    }

    /** @return iterable<list<string>> */
    private function csv(string $path): iterable
    {
        $contents = @file_get_contents($path, length: self::MAX_FILE_BYTES + 1);
        if ($contents === false) {
            throw $this->invalid();
        }
        if (strlen($contents) > self::MAX_FILE_BYTES) {
            throw $this->tooLarge();
        }
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        if (str_contains($contents, "\0") || preg_match('//u', $contents) !== 1) {
            throw $this->error('CSV_ENCODING', 'The CSV file must contain valid UTF-8 text.');
        }

        $delimiter = ';';
        $bestScore = [-1, 0];
        foreach ([';', ','] as $candidate) {
            $score = $this->csvDelimiterScore($contents, $candidate);
            if ($score > $bestScore) {
                $delimiter = $candidate;
                $bestScore = $score;
            }
        }

        yield from $this->csvLines($contents, $delimiter);
    }

    /** @return array{int, int} */
    private function csvDelimiterScore(string $contents, string $delimiter): array
    {
        $columns = 0;
        $matching = 0;
        $sample = 0;
        try {
            foreach ($this->csvLines($contents, $delimiter) as $row) {
                if ($row === ['']) {
                    continue;
                }

                $columns = $columns === 0 ? count($row) : $columns;
                if ($columns > 1 && count($row) === $columns) {
                    ++$matching;
                }
                if (++$sample === 8) {
                    break;
                }
            }
        } catch (DomainException) {
            return [$columns > 1 ? $matching : -1, $columns];
        }

        return [$matching, $columns];
    }

    /** @return iterable<list<string>> */
    private function csvLines(string $contents, string $delimiter): iterable
    {
        // Parse one cell at a time so an untrusted record cannot allocate millions of columns.
        $pattern = '/\G(?:[ \t]*+"((?:[^"]++|"")*+)"[ \t]*+|([^' . $delimiter . '"\r\n]*+))'
            . '([' . $delimiter . ']|\r\n|\n|\r|\z)/';
        $length = strlen($contents);
        $offset = 0;
        $line = [];

        while ($offset <= $length) {
            if ($offset === $length && $line === []) {
                break;
            }
            if (preg_match($pattern, $contents, $match, PREG_UNMATCHED_AS_NULL, $offset) !== 1) {
                throw $this->invalid();
            }

            $line[] = $match[1] !== null ? str_replace('""', '"', $match[1]) : ($match[2] ?? '');
            if (count($line) > self::MAX_COLUMNS) {
                throw $this->tooLarge();
            }

            $offset += strlen($match[0]);
            if ($match[3] !== $delimiter) {
                yield $line;
                $line = [];
            }
        }
    }

    /** @return iterable<list<string>> */
    private function xlsx(string $path): iterable
    {
        $this->validateArchive($path);
        $reader = new Reader();
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $line = array_map($this->cellText(...), $row->toArray());
                    if (!array_is_list($line)) {
                        $line = array_replace(array_fill(0, max(array_keys($line)) + 1, ''), $line);
                    }
                    // OpenSpout can pad rows to the width of the entire worksheet.
                    while ($line !== [] && end($line) === '') {
                        array_pop($line);
                    }

                    yield $line;
                }
                break;
            }
        } finally {
            $reader->close();
        }
    }

    private function cellText(mixed $value): string
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('H:i:s') === '00:00:00'
                ? $value->format('Y-m-d')
                : $value->format('Y-m-d H:i:s'),
            $value instanceof DateInterval => $value->format('%rP%yY%mM%dDT%hH%iM%sS'),
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value) => (string)$value,
            default => '',
        };
    }

    private function validateArchive(string $path): void
    {
        $archive = new ZipArchive();
        if (@$archive->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            throw $this->invalid();
        }

        try {
            if ($archive->numFiles > self::MAX_XLSX_ENTRIES) {
                throw $this->tooLarge();
            }

            $total = 0;
            for ($index = 0; $index < $archive->numFiles; ++$index) {
                $entry = $archive->statIndex($index);
                if ($entry === false || $entry['encryption_method'] !== ZipArchive::EM_NONE) {
                    throw $this->invalid();
                }

                $total += $entry['size'];
                if ($entry['size'] > self::MAX_FILE_BYTES || $total > self::MAX_ARCHIVE_BYTES) {
                    throw $this->tooLarge();
                }
            }

            if ($archive->locateName('[Content_Types].xml') === false || $archive->locateName('xl/workbook.xml') === false) {
                throw $this->invalid();
            }

            for ($index = 0; $index < $archive->numFiles; ++$index) {
                $name = $archive->getNameIndex($index);
                if ($name !== false && preg_match('/\.(?:xml|rels)\z/i', $name) === 1) {
                    $this->validateXml($path, $name);
                }
            }
        } finally {
            $archive->close();
        }
    }

    private function validateXml(string $path, string $entry): void
    {
        $xml = new XMLReader();
        if (!@$xml->open('zip://' . realpath($path) . '#' . $entry, null, LIBXML_NONET)) {
            throw $this->invalid();
        }

        $implicitColumns = 0;
        $closedRoot = false;
        try {
            while (@$xml->read()) {
                if ($xml->nodeType === XMLReader::DOC_TYPE) {
                    throw $this->invalid();
                }
                if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === 0) {
                    $closedRoot = true;
                }
                if ($xml->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($xml->depth === 0) {
                    $closedRoot = $xml->isEmptyElement;
                }
                if ($xml->localName === 'row') {
                    $implicitColumns = 0;
                } elseif ($xml->localName === 'c' && $xml->getAttribute('r') === null && ++$implicitColumns > self::MAX_COLUMNS) {
                    throw $this->tooLarge();
                }
                $this->validateWorksheetElement($xml);

                // OpenSpout follows the workbook's relationship targets for worksheet and metadata parts.
                if ($entry === 'xl/_rels/workbook.xml.rels' && $xml->localName === 'Relationship') {
                    $target = $xml->getAttribute('Target') ?? '';
                    if (preg_match('/\.xml\z/i', $target) !== 1) {
                        throw $this->invalid();
                    }
                }
            }

            if (!$closedRoot) {
                throw $this->invalid();
            }
        } finally {
            $xml->close();
        }
    }

    private function validateWorksheetElement(XMLReader $xml): void
    {
        // OpenSpout uses dimensions, spans and cell references to allocate row buffers.
        if ($xml->localName === 'row') {
            $spans = $xml->getAttribute('spans') ?? '';
            foreach (explode(' ', $spans) as $span) {
                if ($span === '') {
                    continue;
                }
                if (preg_match('/\A[0-9]{1,4}:([0-9]{1,4})\z/', $span, $matches) !== 1 || (int)$matches[1] > self::MAX_COLUMNS) {
                    throw $this->tooLarge();
                }
            }

            return;
        }

        $references = match ($xml->localName) {
            'dimension' => $xml->getAttribute('ref'),
            'c' => $xml->getAttribute('r'),
            default => null,
        };
        if ($references === null) {
            return;
        }

        foreach (explode(':', $references) as $reference) {
            if (preg_match('/\A([A-Z]{1,3})[0-9]{1,7}\z/', $reference, $matches) !== 1) {
                throw $this->invalid();
            }

            $column = 0;
            foreach (str_split($matches[1]) as $letter) {
                $column = $column * 26 + ord($letter) - ord('A') + 1;
            }
            if ($column > self::MAX_COLUMNS) {
                throw $this->tooLarge();
            }
        }
    }

    private function invalid(?Throwable $previous = null): DomainException
    {
        return $this->error('INVALID', 'Unable to read the spreadsheet. Check that the selected file is valid.', previous: $previous);
    }

    private function tooLarge(): DomainException
    {
        return $this->error('SIZE', 'The spreadsheet is too large to import.');
    }

    private function empty(): DomainException
    {
        return $this->error('EMPTY', 'The spreadsheet must contain headers and at least one data row.');
    }

    /** @param array<string,string> $replace */
    private function error(string $key, string $fallback, array $replace = [], ?Throwable $previous = null): DomainException
    {
        $message = LocalizedMessage::get(__FILE__, 'MB_ADMIN_KIT_SPREADSHEET_IMPORT_' . $key, $fallback, $replace);

        return new DomainException($replace === [] ? $message : strtr($message, $replace), previous: $previous);
    }
}
