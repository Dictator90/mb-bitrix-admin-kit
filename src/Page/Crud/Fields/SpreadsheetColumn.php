<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Page\Crud\Fields;

use MB\Bitrix\AdminKit\Field\Select;

/** @internal */
final class SpreadsheetColumn extends Select
{
    public function __construct(string $label, int $columnIndex, private readonly string $samples)
    {
        parent::__construct($label, 'spreadsheet_mapping[' . $columnIndex . ']');
        $this->customAttributes(['aria-label' => $label]);
    }

    public function renderFormField(mixed $value = null, array $formData = []): string
    {
        return parent::renderFormField($value, $formData)
            . '<div class="ui-ctl-bottom">' . htmlspecialcharsbx($this->samples) . '</div>';
    }
}
