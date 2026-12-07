<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Export;

use MB\Bitrix\AdminKit\Contracts\Field\FieldContract;
use MB\Bitrix\AdminKit\Support\AdminCollection;
use MB\Bitrix\AdminKit\Support\Enums\PageType;

/** @internal */
final class SpreadsheetRows
{
    /**
     * @param iterable<mixed> $rows
     * @param list<FieldContract> $fields
     * @return iterable<list<string>>
     */
    public static function values(iterable $rows, array $fields, ExportContext $context): iterable
    {
        foreach ($rows as $row) {
            $row = is_array($row) ? $row : (array)$row;
            $line = [];

            foreach ($fields as $field) {
                $value = method_exists($field, 'isComputed') && method_exists($field, 'computeValue') && $field->isComputed()
                    ? $field->computeValue($row)
                    : ($row[$field->getColumn()] ?? null);
                if (method_exists($field, 'displayValue')) {
                    $value = $field->displayValue(
                        $value,
                        $row,
                        ['page' => 'export', 'field' => $field, 'context' => $context],
                    );
                }

                $line[] = self::stringify($value);
            }

            yield $line;
        }
    }

    /** @return list<FieldContract> */
    public static function fields(ExportContext $context): array
    {
        $fields = $context->fields !== [] ? $context->fields : AdminCollection::make($context->resource->indexFields())->all();

        return array_values(array_filter($fields, static function (mixed $field): bool {
            if (!$field instanceof FieldContract) {
                return false;
            }

            if (!$field->isVisibleOn(PageType::INDEX)) {
                return false;
            }

            if (method_exists($field, 'isExportable') && !$field->isExportable()) {
                return false;
            }

            if (method_exists($field, 'isPrivate') && $field->isPrivate()) {
                return false;
            }

            if (method_exists($field, 'isSystem') && $field->isSystem()) {
                return false;
            }

            return true;
        }));
    }

    private static function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_scalar($value) || $value instanceof \Stringable) {
            return (string)$value;
        }

        return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
