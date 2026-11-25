# Textarea

Класс: `MB\Bitrix\AdminKit\Field\Textarea`.

Назначение: многострочный текст.

## Доступные методы

- `rows(int $rows)` — задаёт число строк.
- `fullWidth(bool $enabled = true)` — включает ширину поля по контейнеру. По умолчанию включено.
- `resize(?string $mode = 'vertical')` — задаёт направление изменения размера. Доступны `vertical`, `horizontal`, `both` и `none`. Значение `null` возвращает стандартное поведение Bitrix.

Пример:
```php
Textarea::make('Описание', 'DESCRIPTION')
    ->rows(8)
    ->resize('vertical');
```

## Значения по умолчанию

- `rows = 5`.
