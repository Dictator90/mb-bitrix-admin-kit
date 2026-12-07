<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Page\Crud\Fields;

use MB\Bitrix\AdminKit\Field\Field;
use MB\Bitrix\AdminKit\Support\AdminString;

/** @internal */
final class SpreadsheetUpload extends Field
{
    public function __construct(string $label, private readonly string $buttonLabel, private readonly string $limits)
    {
        parent::__construct($label, 'spreadsheet_file');
    }

    public function renderFormField(mixed $value = null): string
    {
        $fileId = AdminString::htmlId('adminkit_spreadsheet', 'file');
        $statusId = AdminString::htmlId('adminkit_spreadsheet', 'file_status');
        $buttonLabel = htmlspecialcharsbx($this->buttonLabel);
        $limits = htmlspecialcharsbx($this->limits);

        return <<<HTML
        <input type="file" id="{$fileId}" name="spreadsheet_file" accept=".csv,.xlsx" hidden
            onchange="document.getElementById('{$statusId}').textContent = this.files[0]?.name || ''">
        <button type="button" class="ui-btn ui-btn-light-border" onclick="document.getElementById('{$fileId}').click()">
            {$buttonLabel}
        </button>
        <span class="ui-ctl-title" id="{$statusId}" aria-live="polite"></span>
        <div class="ui-ctl-bottom">{$limits}</div>
        HTML;
    }
}
