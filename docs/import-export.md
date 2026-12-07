# Import / Export

Импорт/экспорт в `mb4it/bitrix-admin-kit` реализован как через `Page\Crud\SpreadsheetPage` и сервисы Resource и Form/DataPipeline.

## Текущий статус

- Экспорт по умолчанию **выключен** и включается единым флагом `exportEnabled()` на ресурсе.
- Флаги `importEnabled()` и `exportEnabled()` включают соответствующие пункты меню. Импорт открывается в слайдере.
- Импорт включает предварительный просмотр и сопоставление колонок.
- Выгрузка CSV и XLSX учитывает фильтр. Действие «Экспорт выбранных» в гриде выгружает CSV.

## Когда использовать

- Когда нужен безопасный массовый обмен данными в форматах CSV и XLSX.
- Когда важно переиспользовать ту же нормализацию и валидацию полей, что и в form save.

## Куда идти дальше

- [Guide: Import / Export](user/guides/import-export.md)
- [Cookbook: Import / Export](user/cookbook/import-export.md)
- [Reference: Actions](user/reference/actions.md)
