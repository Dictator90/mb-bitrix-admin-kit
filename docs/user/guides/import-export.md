# Import / Export

## Что это

Импорт и экспорт CSV и XLSX для `DataManagerResource`.

## Текущий статус

| Возможность | Статус |
|---|---|
| Экспорт в целом | **По умолчанию выключен** (`exportEnabled()`) |
| CSV export UI | Да (когда экспорт включён) |
| Export selected | Да (когда экспорт включён) |
| Export by filter | Да (когда экспорт включён) |
| Full export | По умолчанию выключен (`allowExportAll()`) |
| CSV import service layer | Да |
| Import UI | Открывается в слайдере при `importEnabled(): true` |
| XLSX | Импорт и экспорт через меню обмена |

## Export

### Главный выключатель

Экспорт целиком управляется одним методом `exportEnabled()` (default `false`).
Он действует везде: кнопка экспорта в тулбаре, действие «Экспорт выбранных» в групповой панели
и эндпоинты `action=export`/`export_selected` (прямой URL при выключенном экспорте редиректит на список).

```php
<?php

public function exportEnabled(): bool
{
    return true; // по умолчанию экспорт выключен
}
```

### Базовый пример

```php
<?php

public function exportEnabled(): bool
{
    return true;
}

public function allowExportByFilter(): bool
{
    return true;
}

public function allowExportAll(): bool
{
    return false;
}

public function maxExportRows(): int
{
    return 5000;
}
```

### Политика безопасности

- экспорт выключен по умолчанию — включается явно через `exportEnabled()`;
- нужен `canView(..., 'export')`;
- full export блокируется без selected IDs/filter, пока не включен opt-in (`allowRunAll()` или `resource->allowExportAll()`);
- export by filter можно запретить action-level или resource-level;
- лимит строк контролируется `maxExportRows()`.

## Import

### Подключение слайдера в ресурсе

Для обычного `DataManagerResource` достаточно включить нужные операции. Admin Kit сам добавит пункты меню и откроет форму импорта в слайдере.

```php
public function importEnabled(): bool
{
    return true;
}

public function exportEnabled(): bool
{
    return true;
}
```

Исходные значения обоих флагов — `false`. Выгрузка CSV и XLSX учитывает фильтр таблицы. Для полной выгрузки без фильтра отдельно верните `true` из `allowExportAll()`. Проверки прав на экспорт и лимит `maxExportRows()` применяются в обоих форматах. Действие «Экспорт выбранных» в гриде продолжает выгружать CSV.

Первая строка содержит заголовки. Для XLSX используется первый лист. Редактор видит примеры значений и может поправить предложенные соответствия или пропустить лишние столбцы. Пустой ID создаёт запись, заполненный обновляет существующую. При обновлении участвуют только сопоставленные поля. Для неизвестных идентификаторов и строк с ошибками выводятся сообщения с номерами строк. Предпросмотр рассчитан на 100 столбцов, файлы до 4 МБ и до 1000 строк данных по умолчанию.

Для собственной схемы переопределите `spreadsheetPage()` и верните `new SpreadsheetPage(...)`. `columns` задаёт подписи полей по их кодам. Callback `import` получает сопоставленные поля с номерами строк и формат файла, проверяет права доступа к записям и возвращает `ImportResult`. Callback `export` получает `csv` или `xlsx` и возвращает `ExportResult`. `maxRows` и `hint` задают лимит строк и подсказку на форме.

Для CSV, выгруженного через `SpreadsheetExporter`, отметьте «Файл выгружен из Admin Kit». Это восстанавливает исходное значение ячеек, экранированных при экспорте.

Admin Kit управляет показом звезды в форме импорта через `toolbarFavoriteStar()` ресурса.

### Service layer example

```php
<?php

use MB\Bitrix\AdminKit\Import\ImportAction;
use MB\Bitrix\AdminKit\Import\ImportContext;

$action = ImportAction::make();
$context = new ImportContext($resource);

$result = $action->import($context);
```

## Практические сценарии

- экспорт выбранных записей;
- экспорт по фильтру;
- запрет full export по умолчанию;
- библиотечный CSV импорт без UI-экрана.

## Связанные разделы

- [Actions reference](../reference/actions.md)
- [Bulk actions guide](bulk-actions.md)
- [Cookbook: import/export](../cookbook/import-export.md)
