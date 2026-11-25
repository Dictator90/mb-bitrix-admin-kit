<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Field;

use InvalidArgumentException;

class Textarea extends Field
{
    protected int $rows = 5;

    private ?string $resizeClass = null;

    public function rows(int $rows): static
    {
        $this->rows = $rows;

        return $this;
    }

    public function resize(?string $mode = 'vertical'): static
    {
        $this->resizeClass = match ($mode) {
            null => null,
            'vertical' => 'ui-ctl-resize-y',
            'horizontal' => 'ui-ctl-resize-x',
            'both' => 'adminkit-textarea--resize-both',
            'none' => 'ui-ctl-no-resize',
            default => throw new InvalidArgumentException('Textarea resize mode must be vertical, horizontal, both, none, or null.'),
        };

        return $this;
    }

    /** @param array<string,mixed> $formData */
    public function renderFormField(mixed $value = null, array $formData = []): string
    {
        $val = $this->escapedFormValue($value);
        $name = htmlspecialcharsbx($this->column);
        $reqAttr = $this->requiredAttr();
        $readonlyAttr = $this->formReadonlyAttr($formData);
        $placeholderAttr = $this->placeholderAttr();
        $reactiveAttrs = $this->renderReactiveAttrs();

        $wrapperClasses = ['ui-ctl', 'ui-ctl-textarea'];
        if ($this->resizeClass !== null) {
            $wrapperClasses[] = 'adminkit-textarea';
            $wrapperClasses[] = $this->resizeClass;
        }
        $wrapperAttrs = $this->renderWrapperAttributes(...$wrapperClasses);
        $elementAttrs = $this->renderElementAttributes('ui-ctl-element');

        return <<<HTML
        <div{$wrapperAttrs}>
            <textarea{$elementAttrs} name="{$name}" rows="{$this->rows}"{$reqAttr}{$readonlyAttr}{$placeholderAttr}{$reactiveAttrs}>{$val}</textarea>
        </div>
        HTML;
    }
}
