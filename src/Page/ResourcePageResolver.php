<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Page;

use LogicException;
use MB\Bitrix\AdminKit\Contracts\Page\ResourcePageContract;
use MB\Bitrix\AdminKit\Contracts\ResourceContract;
use MB\Bitrix\AdminKit\Exception\PageNotFoundException;
use MB\Bitrix\AdminKit\Page\Crud\SpreadsheetPage;
use MB\Bitrix\AdminKit\Resource\DataManagerResource;

final class ResourcePageResolver
{
    public function __construct(
        private readonly PageFactory $factory = new PageFactory(),
        private ?\MB\Bitrix\AdminKit\Page\Context\AdminKitContext $context = null
    ) {
    }

    /** @param array<string,mixed> $params */
    public function resolve(ResourceContract $resource, string $pageName, mixed $id = null, array $params = []): ResourcePageContract
    {
        $pages = Pages::make($resource->pages())->setResource($resource);
        $page = $pages->findByName($pageName);

        if (
            $page === null
            && $pageName === SpreadsheetPage::pageName()
            && $resource instanceof DataManagerResource
            && (SpreadsheetPage::isImportEnabled($resource) || SpreadsheetPage::isExportEnabled($resource))
        ) {
            $page = $resource->spreadsheetPage();
        }

        if ($page === null) {
            throw new PageNotFoundException(sprintf(
                'Page "%s" is not registered for resource %s.',
                $pageName,
                $resource::class,
            ));
        }

        if ($page instanceof ResourcePageContract) {
            $page->setResource($resource);
            $page->setContext($id, $params);
        }

        if ($page instanceof \MB\Bitrix\AdminKit\Page\Context\AdminKitContextAwareContract && $this->context !== null) {
            $page->setAdminKitContext($this->context);
        }

        if (!$page instanceof ResourcePageContract) {
            throw new LogicException(sprintf(
                'Page "%s" must implement %s for resource %s.',
                $pageName,
                ResourcePageContract::class,
                $resource::class,
            ));
        }

        return $page;
    }
}
