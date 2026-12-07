# Import / Export

## Задача

Экспортировать и импортировать записи в CSV и XLSX.

## Когда использовать

Для обмена данными с внешними системами и пакетной загрузки.

## Решение

Export запускается из index: по selected ID или по фильтру (если action это разрешает). Полный экспорт без фильтра должен оставаться отключенным по умолчанию.

Для обмена через админку включите `importEnabled()` и `exportEnabled()` по [руководству](../guides/import-export.md). Для CLI и cron можно использовать сервисы напрямую.

## Полный пример

```php
use MB\Bitrix\AdminKit\Export\ExportAction;
use MB\Bitrix\AdminKit\Export\ExportContext;
use MB\Bitrix\AdminKit\Import\ImportAction;
use MB\Bitrix\AdminKit\Import\ImportContext;

$file = ExportAction::make()->execute(new ExportContext($resource, format: 'xlsx'));
$result = ImportAction::make()->import(new ImportContext(
    resource: $resource,
    mappedRows: [['ID' => 17, 'NAME' => 'Новое название']],
    mode: 'merge',
));
```

## Как это работает

Import повторно использует `Form\DataPipeline`, поэтому `normalize()` и валидация полей одинаковы для формы и CSV.

## Что важно учесть

- Для чтения CSV и XLSX в своих сценариях используйте `SpreadsheetReader`.
- Учитывайте `exportable/importable/private/system` поведение полей.
- Для массовых операций обязательно проверяйте права, CSRF и лимиты выполнения.

## Связанные разделы

- [Import / Export](../../import-export.md)
- [Guides: Import / Export](../guides/import-export.md)
