<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Tests\Field;

use InvalidArgumentException;
use MB\Bitrix\AdminKit\Field\HtmlEditor;
use MB\Bitrix\AdminKit\Field\Textarea;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextareaTest extends TestCase
{
    #[DataProvider('resizeModes')]
    public function testResizeModeRendersOnTheWrapper(string $mode, string $class): void
    {
        $html = Textarea::make('Description', 'DESCRIPTION')->resize($mode)->renderFormField('Example');

        self::assertStringContainsString('class="ui-ctl ui-ctl-textarea adminkit-textarea ' . $class . ' ui-ctl-w100"', $html);
        self::assertStringNotContainsString('style=', $html);
    }

    /** @return array<string, array{string, string}> */
    public static function resizeModes(): array
    {
        return [
            'vertical' => ['vertical', 'ui-ctl-resize-y'],
            'horizontal' => ['horizontal', 'ui-ctl-resize-x'],
            'both' => ['both', 'adminkit-textarea--resize-both'],
            'none' => ['none', 'ui-ctl-no-resize'],
        ];
    }

    public function testResizeModeCanBeReplacedAndReset(): void
    {
        $field = Textarea::make('Description', 'DESCRIPTION')->resize()->resize('none');

        self::assertStringContainsString('ui-ctl-no-resize', $field->renderFormField());
        self::assertStringNotContainsString('ui-ctl-resize-y', $field->renderFormField());
        self::assertSame(
            Textarea::make('Description', 'DESCRIPTION')->renderFormField(),
            $field->resize(null)->renderFormField(),
        );
    }

    public function testInvalidModeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Textarea::make('Description', 'DESCRIPTION')->resize('invalid');
    }

    public function testHtmlEditorTextareaFallbackUsesResizeMode(): void
    {
        $html = HtmlEditor::make('SEO text', 'SEO_TEXT')->disableEditor()->resize()->renderFormField();

        self::assertStringContainsString('ui-ctl-resize-y', $html);
    }
}
