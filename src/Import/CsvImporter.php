<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Import;

use MB\Bitrix\AdminKit\Contracts\Field\FieldContract;
use MB\Bitrix\AdminKit\Contracts\Resource\DataManagerResourceContract;
use MB\Bitrix\AdminKit\Contracts\UI\FieldContainerContract;
use MB\Bitrix\AdminKit\Form\DataPipeline;
use MB\Bitrix\AdminKit\Form\FormData;
use MB\Bitrix\AdminKit\Security\PermissionContext;
use MB\Bitrix\AdminKit\Support\AdminCollection;
use MB\Bitrix\AdminKit\Support\Enums\PageType;
use MB\Bitrix\AdminKit\Support\LocalizedMessage;

final class CsvImporter implements ImporterInterface
{
    /** @var array<int,array<string,mixed>> */
    private array $lastParsedRows = [];

    public function __construct(
        private readonly string $delimiter = ',',
        private readonly string $enclosure = '"',
        private readonly string $escape = '\\',
    ) {
    }

    public function parseUploadedFile(mixed $file, ImportContext $context): ImportResult
    {
        $path = $this->resolvePath($file);
        if ($path === null || !is_readable($path)) {
            return (new ImportResult())->addError('file', 'Uploaded CSV file is not readable.');
        }

        $handle = fopen($path, 'r');
        if ($handle === false) {
            return (new ImportResult())->addError('file', 'Unable to open uploaded CSV file.');
        }

        $headers = null;
        $rows = [];
        $line = 0;
        while (($data = fgetcsv($handle, 0, $this->delimiter, $this->enclosure, $this->escape)) !== false) {
            $line++;
            if ($line === 1) {
                if ($data !== []) {
                    $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$data[0]);
                }
                $headers = array_map(static fn (mixed $value): string => trim((string)$value), $data);
                continue;
            }

            $maxRows = $context->maxRows;
            if (count($rows) >= $maxRows) {
                fclose($handle);
                $this->lastParsedRows = $rows;
                return (new ImportResult(count($rows), errors: ['limit' => ['Import row limit exceeded.']]));
            }

            if ($this->isEmptyCsvRow($data)) {
                continue;
            }

            $row = [];
            foreach ($headers ?? [] as $index => $header) {
                $row[$header] = $data[$index] ?? null;
            }
            $rows[] = $row;
        }
        fclose($handle);

        $this->lastParsedRows = $rows;

        return new ImportResult(total: count($rows));
    }

    /** @return array<int,array<string,mixed>> */
    public function parsedRows(): array
    {
        return $this->lastParsedRows;
    }

    public function mapRows(iterable $rows, array $mapping, ImportContext $context): ImportContext
    {
        $mapped = [];
        foreach (AdminCollection::make($rows)->all() as $row) {
            $row = is_array($row) ? $row : (array)$row;
            $item = [];
            foreach (AdminCollection::make($mapping)->all() as $source => $target) {
                if ($target === null || $target === '') {
                    continue;
                }
                $item[(string)$target] = $row[(string)$source] ?? null;
            }
            $mapped[] = $item;
        }

        return $context->withRows($rows, $mapped);
    }

    public function validateRows(ImportContext $context): ImportResult
    {
        $rows = $context->mappedRows !== [] ? $context->mappedRows : $context->rawRows;
        $result = (new ImportResult())->withTotal(count($rows));

        foreach ($rows as $index => $row) {
            $formData = $this->pipeline($context, $row);
            if ($formData->hasErrors()) {
                $result = $result->addError($index + 1, $this->flattenErrors($formData->errors()))->withSkipped();
            }
        }

        return $result;
    }

    public function importRows(ImportContext $context): ImportResult
    {
        $rows = $context->mappedRows !== [] ? $context->mappedRows : $context->rawRows;
        $result = $this->validateRows($context);
        if (!$result->isSuccess() || $context->validateOnly) {
            return $result;
        }

        $result = (new ImportResult())->withTotal(count($rows));
        foreach ($rows as $index => $row) {
            $formData = $this->pipeline($context, $row);
            if ($formData->hasErrors()) {
                $result = $result->addError($index + 1, $this->flattenErrors($formData->errors()))->withSkipped();
                continue;
            }

            $key = $context->mode === 'merge'
                ? $this->mergeKey($context, $row)
                : ($formData->validated()[$context->keyField] ?? null);
            $operation = $this->resolveOperation($context, $key);
            if ($operation === null) {
                $error = $context->mode === 'merge'
                    ? LocalizedMessage::get(
                        __FILE__,
                        'MB_ADMIN_KIT_IMPORT_UNKNOWN_KEY',
                        'The record key is invalid or does not identify an existing record.',
                    )
                    : 'Import mode requires a non-empty key field value.';
                $result = $result->addError($index + 1, $error)->withSkipped();
                continue;
            }

            if (!$this->canPersist($context, $operation, $key)) {
                $result = $result->addError($index + 1, ucfirst($operation) . ' permission denied.')->withSkipped();
                continue;
            }

            if ($operation === 'create') {
                $dbResult = $context->resource->createItemResult($formData);
                if ($dbResult->isSuccess()) {
                    $result = $result->withCreated();
                } else {
                    $result = $result->addError($index + 1, $dbResult->errors())->withSkipped();
                }
                continue;
            }

            $dbResult = $context->resource->updateItemResult($key, $formData);
            if ($dbResult->isSuccess()) {
                $result = $result->withUpdated();
            } else {
                $result = $result->addError($index + 1, $dbResult->errors())->withSkipped();
            }
        }

        return $result;
    }

    /** @return array<int,FieldContract> */
    public function importableFields(DataManagerResourceContract $resource): array
    {
        /** @var list<FieldContract> $fields */
        $fields = [];
        foreach ($resource->formFields() as $item) {
            if ($item instanceof FieldContract) {
                $fields[] = $item;
            } elseif ($item instanceof FieldContainerContract) {
                array_push($fields, ...$item->extractFields());
            }
        }

        $importable = [];
        foreach ($fields as $field) {
            if (
                !$field->isVisibleOn(PageType::FORM)
                || (method_exists($field, 'isImportable') && !$field->isImportable())
                || (method_exists($field, 'isPrivate') && $field->isPrivate())
                || (method_exists($field, 'isSystem') && $field->isSystem())
            ) {
                continue;
            }

            $importable[] = $field;
        }

        return $importable;
    }

    private function pipeline(ImportContext $context, array $row): FormData
    {
        $fields = $this->importableFields($context->resource);
        if ($context->mode === 'merge') {
            $key = $this->mergeKey($context, $row);
            $isUpdate = $key !== null && $key !== '';
            $fields = array_values(array_filter(
                $fields,
                static fn (FieldContract $field): bool => $field->getColumn() !== $context->keyField
                    && (!$isUpdate || array_key_exists($field->getColumn(), $row)),
            ));
            $row['_mode'] = $isUpdate ? 'edit' : 'create';
            $row['_id'] = $isUpdate ? $key : null;
        }

        return (new DataPipeline())->process($fields, $row);
    }

    /** @param array<string,mixed> $row */
    private function mergeKey(ImportContext $context, array $row): mixed
    {
        $key = $row[$context->keyField] ?? null;

        return is_string($key) ? trim($key) : $key;
    }

    private function resolveOperation(ImportContext $context, mixed $key): ?string
    {
        if ($context->mode === 'create') {
            return 'create';
        }

        if ($context->mode === 'merge') {
            if ($key === null || $key === '') {
                return 'create';
            }

            return (is_string($key) || is_int($key)) && $context->resource->findItem($key) ? 'update' : null;
        }

        if ($key === null || $key === '') {
            return null;
        }

        if ($context->mode === 'update') {
            return 'update';
        }

        if ($context->mode === 'upsert') {
            return $context->resource->findItem($key) ? 'update' : 'create';
        }

        return null;
    }

    private function canPersist(ImportContext $context, string $operation, mixed $key): bool
    {
        $permissionContext = new PermissionContext(
            $context->userId,
            null,
            $context->resource,
            $operation,
            $operation === 'update' ? $context->resource->findItem($key) : null,
        );

        return $operation === 'create'
            ? $context->resource->canCreate($permissionContext)
            : $context->resource->canUpdate($permissionContext);
    }

    /** @return string[] */
    private function flattenErrors(array $errors): array
    {
        $flat = [];
        foreach ($errors as $messages) {
            foreach ((array)$messages as $message) {
                $flat[] = (string)$message;
            }
        }

        return $flat;
    }

    private function resolvePath(mixed $file): ?string
    {
        if (is_string($file)) {
            return $file;
        }

        if (is_array($file)) {
            return isset($file['tmp_name']) ? (string)$file['tmp_name'] : null;
        }

        if ($file instanceof \SplFileInfo) {
            return $file->getPathname();
        }

        return null;
    }

    /** @param array<int,mixed> $row */
    private function isEmptyCsvRow(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim((string)$value) !== '') {
                return false;
            }
        }

        return true;
    }
}
