<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Tests\Page;

use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Server;
use Bitrix\UI\Toolbar\ButtonLocation;
use Bitrix\UI\Toolbar\Facade\Toolbar;
use MB\Bitrix\AdminKit\Exception\PageNotFoundException;
use MB\Bitrix\AdminKit\Import\ImportResult;
use MB\Bitrix\AdminKit\Page\Crud\SpreadsheetPage;
use MB\Bitrix\AdminKit\Page\ResourcePageResolver;
use MB\Bitrix\AdminKit\Support\AdminString;
use MB\Bitrix\AdminKit\Tests\Fixtures\ProductResource;
use MB\Bitrix\AdminKit\Tests\Support\ComponentApplicationStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpreadsheetPageTest extends TestCase
{
    public function testToolbarOpensImportInSliderAndDownloadsBothFormats(): void
    {
        $menu = SpreadsheetPage::toolbarAction('/bitrix/admin/catalog.php?lang=ru', 'inventory', 740);

        self::assertSame(ButtonLocation::RIGHT, $menu->getLocation());
        self::assertFalse($menu->isSplit());

        $items = $menu->getItems();
        self::assertCount(3, $items);
        self::assertSame(['width' => 740, 'gridId' => null], $items[0]->getSidePanel());

        foreach ($items as $index => $item) {
            parse_str((string) parse_url($item->getUrl(), PHP_URL_QUERY), $query);
            self::assertSame('ru', $query['lang']);
            self::assertSame('inventory', $query['page']);
            self::assertSame('spreadsheet', $query['admin_page']);
            self::assertSame([null, 'csv', 'xlsx'][$index], $query['spreadsheet_export'] ?? null);
        }
    }

    public function testTheResourceFlagsEnableTheTransferRouteAndMenuItems(): void
    {
        $resource = new class () extends ProductResource {
            public bool $enableImport = false;
            public bool $enableExport = false;

            public function importEnabled(): bool
            {
                return $this->enableImport;
            }

            public function exportEnabled(): bool
            {
                return $this->enableExport;
            }
        };
        $resolver = new ResourcePageResolver();

        foreach ([[true, false, 1], [false, true, 2], [true, true, 3]] as [$import, $export, $itemCount]) {
            $resource->enableImport = $import;
            $resource->enableExport = $export;
            $page = $resolver->resolve($resource, 'spreadsheet');

            self::assertInstanceOf(SpreadsheetPage::class, $page);
            self::assertSame($resource, $page->resource());
            $action = SpreadsheetPage::toolbarAction(
                '/bitrix/admin/catalog.php',
                $resource::getId(),
                import: SpreadsheetPage::isImportEnabled($resource),
                export: SpreadsheetPage::isExportEnabled($resource),
            );
            self::assertCount($itemCount, $action->getItems());
        }

        $resource->enableImport = false;
        $resource->enableExport = false;
        $this->expectException(PageNotFoundException::class);
        $resolver->resolve($resource, 'spreadsheet');
    }

    /** @return iterable<string,array{string,bool,string,bool}> */
    public static function spreadsheetFormats(): iterable
    {
        yield 'XLSX ignores CSV opt-in' => ['xlsx', true, "'=From first column", false];
        yield 'external CSV preserves input' => ['csv', false, "'=From first column", true];
        yield 'Admin Kit CSV restores original value' => ['csv', true, '=From first column', false];
    }

    #[DataProvider('spreadsheetFormats')]
    public function testApplyUsesTheStagedRowsOnlyOnceAfterCsrfAndMappingChecks(
        string $format,
        bool $unescape,
        string $firstValue,
        bool $favoriteStar,
    ): void {
        $resource = new class ($favoriteStar) extends ProductResource {
            public function __construct(private readonly bool $favoriteStar)
            {
            }

            public function importEnabled(): bool
            {
                return true;
            }

            public function toolbarFavoriteStar(): bool
            {
                return $this->favoriteStar;
            }
        };
        $received = [];
        $page = (new SpreadsheetPage(
            columns: ['NAME' => 'Product name', 'SKU' => 'SKU'],
            import: static function (array $rows, string $format) use (&$received): ImportResult {
                $received[] = [$rows, $format];

                return new ImportResult(total: 1, updated: 1);
            },
        ))->setResource($resource);
        $session = Application::getInstance()->getSession();
        $session->set('MB_ADMIN_KIT_SPREADSHEET', [
            'resource' => AdminString::cacheKey('spreadsheet', [null, $resource::class, $resource::getId()]),
            'user' => (string) $page->currentUserId(),
            'expires' => time() + 60,
            'ticket' => 'expected-ticket',
            'name' => 'preview.' . $format,
            'format' => $format,
            'headers' => ['Duplicate label', 'Duplicate label'],
            'rows' => [["'=From first column", '<From second column>']],
        ]);

        $originalFavoriteStar = Toolbar::hasFavoriteStar();
        $originalApplication = $GLOBALS['APPLICATION'];
        $GLOBALS['APPLICATION'] = new ComponentApplicationStub();
        try {
            $input = [
                'spreadsheet_step' => 'apply',
                'spreadsheet_adminkit_csv' => $unescape ? 'Y' : '',
                'spreadsheet_ticket' => 'expected-ticket',
                'spreadsheet_mapping' => [0 => 'NAME', 1 => 'SKU'],
                'spreadsheet_rows' => [2 => ['NAME' => 'Browser input', 'SKU' => 'Browser input']],
            ];

            $this->renderPost($page, $input);
            self::assertSame($favoriteStar, Toolbar::hasFavoriteStar());
            self::assertSame([], $received);
            self::assertTrue($session->has('MB_ADMIN_KIT_SPREADSHEET'));

            $duplicate = ['spreadsheet_mapping' => [0 => 'SKU', 1 => 'SKU'], 'sessid' => bitrix_sessid()] + $input;
            $preview = $this->renderPost($page, $duplicate);
            self::assertStringContainsString('ui-alert-danger', $preview);
            self::assertStringContainsString('data-adminkit-tabs-prerendered', $preview);
            self::assertStringContainsString('spreadsheet_mapping[0]', $preview);
            self::assertStringContainsString('spreadsheet_mapping[1]', $preview);
            self::assertMatchesRegularExpression('/data-hint="[^"]*&lt;From second column&gt;"/', $preview);
            self::assertStringNotContainsString('ui-ctl-bottom', $preview);
            self::assertSame($format === 'csv', str_contains($preview, "inputName: 'spreadsheet_adminkit_csv'"));
            self::assertSame([], $received);

            $valid = ['sessid' => bitrix_sessid()] + $input;
            $result = $this->renderPost($page, $valid);
            self::assertStringContainsString('ui-alert-success', $result);
            self::assertSame([[[
                2 => ['NAME' => $firstValue, 'SKU' => '<From second column>'],
            ], $format]], $received);
            self::assertFalse($session->has('MB_ADMIN_KIT_SPREADSHEET'));

            $this->renderPost($page, $valid);
            self::assertCount(1, $received);
        } finally {
            if ($originalFavoriteStar) {
                Toolbar::addFavoriteStar();
            } else {
                Toolbar::deleteFavoriteStar();
            }
            $GLOBALS['APPLICATION'] = $originalApplication;
            $session->remove('MB_ADMIN_KIT_SPREADSHEET');
        }
    }

    /** @param array<string,mixed> $post */
    private function renderPost(SpreadsheetPage $page, array $post): string
    {
        $context = Context::getCurrent();
        $originalRequest = $context->getRequest();
        $originalServer = $context->getServer();
        $path = '/bitrix/admin/catalog.php?page=product&admin_page=spreadsheet&lang=ru&IFRAME=Y';
        $query = ['page' => 'product', 'admin_page' => 'spreadsheet', 'lang' => 'ru', 'IFRAME' => 'Y'];
        $server = new Server(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $path]);
        $request = new HttpRequest($server, $query, $post, [], []);
        $context->initialize($request, $context->getResponse(), $server);
        $page->request = $request;
        ob_start();

        try {
            $page->render();

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            $context->initialize($originalRequest, $context->getResponse(), $originalServer);
            $page->request = $originalRequest;
        }
    }
}