<?php

declare(strict_types=1);

namespace MB\Bitrix\AdminKit\Page\Crud;

use Bitrix\Main\Application;
use Bitrix\UI\Buttons\Color;
use Bitrix\UI\Toolbar\ButtonLocation;
use Closure;
use DomainException;
use InvalidArgumentException;
use MB\Bitrix\AdminKit\Bitrix\Toolbar\ToolbarRenderer;
use MB\Bitrix\AdminKit\Contracts\Resource\CrudResourceContract;
use MB\Bitrix\AdminKit\Contracts\Resource\DataManagerResourceContract;
use MB\Bitrix\AdminKit\Export\ExportAction;
use MB\Bitrix\AdminKit\Export\ExportContext;
use MB\Bitrix\AdminKit\Export\ExportResult;
use MB\Bitrix\AdminKit\Export\SpreadsheetExporter;
use MB\Bitrix\AdminKit\Field\Password;
use MB\Bitrix\AdminKit\Field\Text;
use MB\Bitrix\AdminKit\Grid\GridDataLoader;
use MB\Bitrix\AdminKit\Grid\GridQueryBuilder;
use MB\Bitrix\AdminKit\Import\CsvImporter;
use MB\Bitrix\AdminKit\Import\ImportAction;
use MB\Bitrix\AdminKit\Import\ImportContext;
use MB\Bitrix\AdminKit\Import\ImportResult;
use MB\Bitrix\AdminKit\Import\SpreadsheetReader;
use MB\Bitrix\AdminKit\Manager\AssetManager;
use MB\Bitrix\AdminKit\Manager\ToolbarAction;
use MB\Bitrix\AdminKit\Page\ResourcePage;
use MB\Bitrix\AdminKit\Resource\DataManagerResource;
use MB\Bitrix\AdminKit\Security\PermissionContext;
use MB\Bitrix\AdminKit\Support\AdminString;
use MB\Bitrix\AdminKit\Support\LocalizedMessage;
use MB\Bitrix\AdminKit\Support\ResponseTerminator;
use MB\Bitrix\AdminKit\Support\UrlGenerator;

/**
 * @phpstan-type Stage array{
 *     resource: string, user: string, expires: int, ticket: string, name: string, format: string,
 *     headers: list<string>, rows: list<list<string>>
 * }
 */
final class SpreadsheetPage extends ResourcePage
{
    private const SESSION_KEY = 'MB_ADMIN_KIT_SPREADSHEET';
    private const MAX_FILE_BYTES = 4 * 1024 * 1024;
    private const MAX_STAGE_BYTES = 4 * 1024 * 1024;
    private const MAX_COLUMNS = 100;
    private const PREVIEW_ROWS = 3;
    private const FORMATS = ['csv', 'xlsx'];

    /**
     * @param array<string,string> $columns Import column labels indexed by field code.
     * @param (Closure(array<int,array<string,string>>, string): ImportResult)|null $import
     *        Receives rows keyed by their logical spreadsheet row number and the source format.
     *        Custom import callbacks must enforce the applicable permissions for each record.
     * @param (Closure(string): ExportResult)|null $export Receives the requested format.
     *        Custom export callbacks must enforce the resource's export policy.
     */
    public function __construct(
        private readonly array $columns = [],
        private readonly ?Closure $import = null,
        private readonly ?Closure $export = null,
        private readonly string $hint = '',
        private readonly int $maxRows = 1000,
    ) {
        if ($maxRows < 1) {
            throw new InvalidArgumentException('The import row limit must be positive.');
        }
        parent::__construct();
    }

    public static function pageName(): string
    {
        return 'spreadsheet';
    }

    public function title(): string
    {
        return self::message('IMPORT', 'Import');
    }

    public static function toolbarAction(
        string $baseUrl,
        string $resourceId,
        int $width = 720,
        bool $import = true,
        bool $export = true,
    ): ToolbarAction {
        $urls = new UrlGenerator($baseUrl);
        $items = [];
        if ($import) {
            $items[] = ToolbarAction::make(self::message('IMPORT', 'Import'), 'spreadsheet-import')
                ->url($urls->resourceUrl($resourceId, ['admin_page' => self::pageName()]))
                ->sidePanel($width);
        }

        if ($export) {
            foreach (self::FORMATS as $format) {
                $items[] = ToolbarAction::make(
                    self::message('EXPORT_FORMAT', 'Export #FORMAT#', ['#FORMAT#' => strtoupper($format)]),
                    'spreadsheet-export-' . $format,
                )->url($urls->resourceUrl($resourceId, [
                    'admin_page' => self::pageName(),
                    'spreadsheet_export' => $format,
                ]));
            }
        }

        $label = match (true) {
            $import && $export => self::message('MENU', 'Import and export'),
            $import => self::message('IMPORT', 'Import'),
            default => self::message('EXPORT', 'Export'),
        };

        return ToolbarAction::make($label, 'spreadsheet')
            ->color(Color::LIGHT_BORDER)
            ->location(ButtonLocation::RIGHT)
            ->items($items);
    }

    public static function isImportEnabled(CrudResourceContract $resource): bool
    {
        return $resource instanceof DataManagerResource && $resource->importEnabled();
    }

    public static function isExportEnabled(CrudResourceContract $resource): bool
    {
        return $resource instanceof DataManagerResource && $resource->exportEnabled();
    }

    public function render(): void
    {
        global $APPLICATION;

        $resource = $this->resource();
        $format = $this->request->get('spreadsheet_export');
        $download = !$this->isPost() && $format !== null;
        $assets = (new AssetManager())->forForm()->addExtensions(['ui.layout-form', 'ui.alerts']);
        if ($this->request->get('IFRAME') === 'Y') {
            $assets->forSidePanel();
        }
        $assets->load();
        $APPLICATION->SetTitle($download ? self::message('EXPORT', 'Export') : $this->title());

        if (
            !$resource instanceof CrudResourceContract
            || !($download ? self::isExportEnabled($resource) : self::isImportEnabled($resource))
            || !$this->canViewFor($resource, $download ? 'export' : 'import')
        ) {
            $this->alert('danger', self::message('DENIED', 'You do not have permission to perform this operation.'));
            return;
        }

        if ($download) {
            $this->download($resource, $format);
            return;
        }

        (new ToolbarRenderer())->renderTitle(favoriteStar: $resource->toolbarFavoriteStar());

        if (!$this->canImport($resource)) {
            $this->alert('danger', self::message('DENIED', 'You do not have permission to perform this operation.'));
            return;
        }

        $columns = $this->importColumns($resource);
        if ($columns === []) {
            $this->alert('danger', self::message('NO_COLUMNS', 'No importable fields are configured for this resource.'));
            return;
        }

        if (!$this->isPost()) {
            $this->renderUpload();
            return;
        }

        if (!check_bitrix_sessid()) {
            $this->alert('danger', self::message('SESSION_EXPIRED', 'Session expired. Reload the page and try again.'));
            $this->renderUpload();
            return;
        }

        // PHPStan's Bitrix Application stub does not model the session API.
        $session = Application::getInstance()->getSession(); // @phpstan-ignore method.notFound
        $step = $this->request->getPost('spreadsheet_step');
        if ($step === 'preview') {
            $stage = $this->stageUpload($resource);
            if ($stage === null) {
                $this->renderUpload();
                return;
            }

            $session->set(self::SESSION_KEY, $stage);
            $this->renderMapping($stage, $columns, $this->suggestMapping($stage['headers'], $columns));
            return;
        }

        $stage = $session->get(self::SESSION_KEY);
        if (is_array($stage) && $stage['expires'] < time()) {
            $session->remove(self::SESSION_KEY);
            $stage = null;
        }

        $ticket = $this->request->getPost('spreadsheet_ticket');
        if (
            $step !== 'apply'
            || !is_array($stage)
            || $stage['resource'] !== $this->stageResource($resource)
            || $stage['user'] !== (string) $this->currentUserId()
            || !is_string($ticket)
            || !hash_equals($stage['ticket'], $ticket)
        ) {
            $this->alert('danger', self::message('PREVIEW_EXPIRED', 'The preview has expired. Upload the file again.'));
            $this->renderUpload();
            return;
        }

        $adminKitCsv = $stage['format'] === 'csv'
            && $this->request->getPost('spreadsheet_adminkit_csv') === 'Y';
        $submitted = $this->request->getPost('spreadsheet_mapping');
        $mapping = $this->validateMapping($submitted, $stage['headers'], $columns);
        if ($mapping === []) {
            $this->alert('danger', self::message(
                'INVALID_MAPPING',
                'Select at least one field. You can assign each field to only one column.',
            ));
            $this->renderMapping($stage, $columns, is_array($submitted) ? $submitted : [], $adminKitCsv);
            return;
        }

        $session->remove(self::SESSION_KEY);
        $rows = [];
        foreach ($stage['rows'] as $rowIndex => $row) {
            foreach ($mapping as $columnIndex => $target) {
                $value = $row[$columnIndex] ?? '';
                $rows[$rowIndex + 2][$target] = $adminKitCsv ? SpreadsheetExporter::unescapeCsvCell($value) : $value;
            }
        }

        $this->renderResult($this->runImport($resource, $rows, $stage['format']));
    }

    private function canViewFor(CrudResourceContract $resource, string $operation): bool
    {
        return $resource->canView(new PermissionContext($this->currentUserId(), resource: $resource, operation: $operation));
    }

    private function canImport(CrudResourceContract $resource): bool
    {
        return $resource->canCreate(new PermissionContext($this->currentUserId(), resource: $resource, operation: 'import.create'))
            || $resource->canUpdate(new PermissionContext($this->currentUserId(), resource: $resource, operation: 'import.update'));
    }

    /** @return array<string,string> */
    private function importColumns(CrudResourceContract $resource, bool $forExport = false): array
    {
        if (!$forExport && $this->import !== null) {
            return $this->columns;
        }

        if (!$resource instanceof DataManagerResourceContract) {
            return [];
        }

        $columns = [];
        foreach ((new CsvImporter())->importableFields($resource) as $field) {
            if ($forExport && (!$field->isExportable() || $field instanceof Password)) {
                continue;
            }

            $code = $field->getColumn();
            $columns[$code] = $this->columns[$code] ?? $field->getLabel();
        }
        if ($columns === [] && !$forExport) {
            return [];
        }

        $primary = $resource->getPrimaryKey();
        if (!isset($columns[$primary])) {
            $columns = [$primary => $this->columns[$primary] ?? self::message(
                'LOOKUP_KEY',
                '#FIELD# (record identifier)',
                ['#FIELD#' => $primary],
            )] + $columns;
        }

        return $columns;
    }

    /** @return Stage|null */
    private function stageUpload(CrudResourceContract $resource): ?array
    {
        $file = $this->request->getFile('spreadsheet_file'); // @phpstan-ignore method.notFound
        $path = is_array($file) ? ($file['tmp_name'] ?? null) : null;
        if (
            !is_array($file)
            || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($path)
            || !is_uploaded_file($path)
        ) {
            $this->alert('danger', self::message('UPLOAD_FAILED', 'Unable to upload the file. Check its size and try again.'));
            return null;
        }

        $size = filesize($path);
        if ($size === false || $size < 1 || $size > self::MAX_FILE_BYTES) {
            $this->alert('danger', $this->limitsText());
            return null;
        }

        $fileName = is_string($file['name'] ?? null) ? $file['name'] : '';
        $format = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (!in_array($format, self::FORMATS, true)) {
            $this->alert('danger', self::message('FORMAT', 'Select a CSV or XLSX file.'));
            return null;
        }

        try {
            $spreadsheet = (new SpreadsheetReader())->read($path, $format, $this->maxRows);
        } catch (DomainException $exception) {
            $this->alert('danger', $exception->getMessage());
            return null;
        }

        if (count($spreadsheet['headers']) > self::MAX_COLUMNS || strlen(serialize($spreadsheet)) > self::MAX_STAGE_BYTES) {
            $this->alert('danger', self::message('PREVIEW_LIMIT', 'The spreadsheet is too large to preview. Reduce its size and try again.'));
            return null;
        }

        return [
            'resource' => $this->stageResource($resource),
            'user' => (string) $this->currentUserId(),
            'expires' => time() + 1800,
            'ticket' => bin2hex(random_bytes(16)),
            'name' => basename(str_replace('\\', '/', $fileName)),
            'format' => $format,
            'headers' => $spreadsheet['headers'],
            'rows' => $spreadsheet['rows'],
        ];
    }

    private function stageResource(CrudResourceContract $resource): string
    {
        return AdminString::cacheKey('spreadsheet', [
            $this->adminKitContext()?->scopeId,
            $resource::class,
            $resource::getId(),
        ]);
    }

    /**
     * @param list<string> $headers
     * @param array<string,string> $columns
     * @return array<int,string>
     */
    private function suggestMapping(array $headers, array $columns): array
    {
        $targetsByLabel = [];
        foreach ($columns as $code => $label) {
            foreach ([mb_strtolower($code), mb_strtolower(trim($label))] as $alias) {
                $targetsByLabel[$alias][$code] = $code;
            }
        }

        $mapping = [];
        $used = [];
        foreach ($headers as $index => $header) {
            $candidates = $targetsByLabel[mb_strtolower(trim($header))] ?? [];
            if (count($candidates) === 1) {
                $target = reset($candidates);
                if (!isset($used[$target])) {
                    $mapping[$index] = $target;
                    $used[$target] = true;
                }
            }
        }

        return $mapping;
    }

    /**
     * @param list<string> $headers
     * @param array<string,string> $columns
     * @return array<int,string>
     */
    private function validateMapping(mixed $submitted, array $headers, array $columns): array
    {
        if (!is_array($submitted) || count($submitted) > count($headers)) {
            return [];
        }

        $mapping = [];
        $used = [];
        foreach ($submitted as $index => $target) {
            if (!is_int($index) || !array_key_exists($index, $headers) || !is_string($target)) {
                return [];
            }
            if ($target === '') {
                continue;
            }
            if (!isset($columns[$target]) || isset($used[$target])) {
                return [];
            }

            $mapping[$index] = $target;
            $used[$target] = true;
        }

        return $mapping;
    }

    /** @param array<int,array<string,string>> $rows */
    private function runImport(CrudResourceContract $resource, array $rows, string $format): ImportResult
    {
        if ($this->import !== null) {
            return ($this->import)($rows, $format);
        }

        if (!$resource instanceof DataManagerResourceContract) {
            return ImportResult::empty();
        }

        return ImportAction::make()->import(new ImportContext(
            resource: $resource,
            mappedRows: $rows,
            userId: $this->currentUserId(),
            mode: 'merge',
            request: $this->request,
            keyField: $resource->getPrimaryKey(),
            maxRows: $this->maxRows,
        ));
    }

    private function download(CrudResourceContract $resource, mixed $format): void
    {
        if (!in_array($format, self::FORMATS, true)) {
            $this->alert('danger', self::message('FORMAT', 'Select a CSV or XLSX file.'));
            return;
        }

        if ($this->export !== null) {
            $result = ($this->export)($format);
        } elseif ($resource instanceof DataManagerResourceContract) {
            $fields = [];
            foreach ($this->importColumns($resource, forExport: true) as $code => $label) {
                $fields[] = Text::make($label, $code);
            }
            $page = $resource->indexPage();
            $gridContext = (new GridDataLoader())->makeContext($resource, $page->buildGrid(), $this->request);
            $query = (new GridQueryBuilder())->build($resource, $gridContext, $page->definition());
            $result = (new ExportAction(exporter: new SpreadsheetExporter(delimiter: ';')))->execute(new ExportContext(
                resource: $resource,
                filter: $query['filter'] ?? [],
                fields: $fields,
                userId: $this->currentUserId(),
                format: $format,
                gridContext: $gridContext,
            ));
        } else {
            $this->alert('danger', self::message('NO_EXPORT', 'Export is not configured for this resource.'));
            return;
        }

        if (!$result->isSuccess()) {
            foreach ($result->errors as $error) {
                $this->alert('danger', $error);
            }
            return;
        }

        $this->clearOutputBuffers();
        $filename = $result->filename !== '' ? $result->filename : 'spreadsheet.' . $format;
        header('Content-Type: ' . $result->contentType);
        header('Content-Disposition: attachment; filename="spreadsheet.' . $format . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $result->content;
        ResponseTerminator::terminate();
    }

    private function renderUpload(): void
    {
        $fileId = AdminString::htmlId('adminkit_spreadsheet', 'file');
        $statusId = AdminString::htmlId('adminkit_spreadsheet', 'file_status');
        ?>
        <form method="post" enctype="multipart/form-data" action="<?= self::escape($this->formUrl()) ?>">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="spreadsheet_step" value="preview">
            <div class="ui-form ui-form-section">
                <?php if ($this->hint !== '') : ?>
                    <div class="ui-form-row">
                        <div class="ui-form-content"><p><?= self::escape($this->hint) ?></p></div>
                    </div>
                <?php endif; ?>
                <div class="ui-form-row ui-form-row-middle">
                    <div class="ui-form-label">
                        <label class="ui-ctl-label-text" for="<?= $fileId ?>"><?= self::label('FILE', 'Spreadsheet') ?></label>
                    </div>
                    <div class="ui-form-content">
                        <input type="file" id="<?= $fileId ?>" name="spreadsheet_file" accept=".csv,.xlsx" hidden
                            onchange="document.getElementById('<?= $statusId ?>').textContent = this.files[0]?.name || ''">
                        <button type="button" class="ui-btn ui-btn-light-border"
                            onclick="document.getElementById('<?= $fileId ?>').click()">
                            <?= self::label('CHOOSE_FILE', 'Choose file') ?>
                        </button>
                        <span class="ui-ctl-title" id="<?= $statusId ?>" aria-live="polite"></span>
                        <div class="ui-ctl-bottom"><?= self::escape($this->limitsText()) ?></div>
                    </div>
                </div>
            </div>
            <?php $this->renderButtons(self::message('PREVIEW', 'Preview columns')); ?>
        </form>
        <?php
    }

    /**
     * @param Stage $stage
     * @param array<string,string> $columns
     * @param array<int|string,mixed> $mapping
     */
    private function renderMapping(array $stage, array $columns, array $mapping, bool $adminKitCsv = false): void
    {
        $preview = array_slice($stage['rows'], 0, self::PREVIEW_ROWS);
        ?>
        <form method="post" action="<?= self::escape($this->formUrl()) ?>">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="spreadsheet_step" value="apply">
            <input type="hidden" name="spreadsheet_ticket" value="<?= self::escape($stage['ticket']) ?>">
            <div class="ui-form ui-form-section">
                <div class="ui-form-row">
                    <div class="ui-form-content">
                        <p><strong><?= self::escape($stage['name']) ?></strong></p>
                        <p><?= self::label('ROW_COUNT', 'Data rows: #COUNT#.', ['#COUNT#' => (string) count($stage['rows'])]) ?></p>
                        <p><?= self::label('MAP_HELP', 'Match the file columns to the fields you want to import.') ?></p>
                    </div>
                </div>
                <?php foreach ($stage['headers'] as $index => $header) :
                    $fieldId = AdminString::htmlId('adminkit_spreadsheet_column', (string) $index);
                    $samples = [];
                    foreach ($preview as $row) {
                        $sample = trim($row[$index] ?? '');
                        $samples[] = $sample === '' ? '—' : self::previewText($sample);
                    }
                    ?>
                    <div class="ui-form-row">
                        <div class="ui-form-label">
                            <label class="ui-ctl-label-text" for="<?= $fieldId ?>">
                                <?= self::escape(($index + 1) . '. ' . ($header !== '' ? self::previewText($header) : self::message('UNNAMED', 'Unnamed column'))) ?>
                            </label>
                        </div>
                        <div class="ui-form-content">
                            <div class="ui-ctl ui-ctl-after-icon ui-ctl-dropdown ui-ctl-w100">
                                <div class="ui-ctl-after ui-ctl-icon-angle"></div>
                                <select class="ui-ctl-element" id="<?= $fieldId ?>" name="spreadsheet_mapping[<?= $index ?>]">
                                    <option value=""><?= self::label('IGNORE', 'Skip column') ?></option>
                                    <?php foreach ($columns as $code => $label) : ?>
                                        <option value="<?= self::escape($code) ?>"<?= ($mapping[$index] ?? null) === $code ? ' selected' : '' ?>>
                                            <?= self::escape($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="ui-ctl-bottom"><?= self::escape(implode(' · ', $samples)) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php if ($stage['format'] === 'csv') : ?>
                    <div class="ui-form-row">
                        <div class="ui-form-content">
                            <label class="ui-ctl ui-ctl-checkbox">
                                <input type="checkbox" class="ui-ctl-element" name="spreadsheet_adminkit_csv" value="Y"<?= $adminKitCsv ? ' checked' : '' ?>>
                                <span class="ui-ctl-label-text"><?= self::label('ADMINKIT_CSV', 'The file was exported from Admin Kit') ?></span>
                            </label>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
            <?php $this->renderButtons(self::message('APPLY', 'Import data'), true); ?>
        </form>
        <?php
    }

    private function renderResult(ImportResult $result): void
    {
        $this->alert($result->isSuccess() ? 'success' : 'warning', self::message(
            'RESULT',
            'Rows: #TOTAL#. Created: #CREATED#. Updated: #UPDATED#. Skipped: #SKIPPED#.',
            [
                '#TOTAL#' => (string) $result->total,
                '#CREATED#' => (string) $result->created,
                '#UPDATED#' => (string) $result->updated,
                '#SKIPPED#' => (string) $result->skipped,
            ],
        ));
        if (!$result->isSuccess()) {
            echo '<ul class="adminkit-spreadsheet__errors">';
            foreach ($result->errors as $row => $messages) {
                $prefix = '';
                if (is_int($row)) {
                    $line = $this->import === null ? $row + 1 : $row;
                    $prefix = self::message('ERROR_ROW', 'Row #ROW#', ['#ROW#' => (string) $line]) . ' — ';
                }
                foreach ((array) $messages as $message) {
                    if (is_scalar($message)) {
                        echo '<li>' . self::escape($prefix . (string) $message) . '</li>';
                    }
                }
            }
            echo '</ul>';
        }

        $this->renderButtons(null, true);
    }

    private function renderButtons(?string $submit, bool $canReplaceFile = false): void
    {
        global $APPLICATION;

        $buttons = [];
        if ($submit !== null) {
            $buttons[] = ['TYPE' => 'save', 'CAPTION' => $submit];
        }
        if ($canReplaceFile) {
            $buttons[] = [
                'TYPE' => 'close',
                'CAPTION' => self::message('ANOTHER_FILE', 'Choose another file'),
                'LINK' => $this->formUrl(),
            ];
        }

        $buttons[] = [
            'TYPE' => 'cancel',
            'CAPTION' => self::message('CLOSE', 'Close'),
            'LINK' => $this->listUrls()->indexUrl($this->resource()),
            'ONCLICK' => $this->request->get('IFRAME') === 'Y'
                ? 'const slider = window.top.BX?.SidePanel?.Instance?.getTopSlider(); if (slider) { slider.close(); return false; }'
                : '',
        ];

        $APPLICATION->IncludeComponent('bitrix:ui.button.panel', '', [
            'BUTTONS' => $buttons,
            'ALIGN' => 'left',
            'FRAME' => false,
        ]);
    }

    private function formUrl(): string
    {
        $params = ['admin_page' => self::pageName()];
        if ($this->request->get('IFRAME') === 'Y') {
            $params['IFRAME'] = 'Y';
            $frameType = $this->request->get('IFRAME_TYPE');
            if ($frameType === 'SIDE_SLIDER' || $frameType === 'PUBLIC_FRAME') {
                $params['IFRAME_TYPE'] = $frameType;
            }
        }

        return $this->listUrls()->resourceUrl($this->resource(), $params);
    }

    private function listUrls(): UrlGenerator
    {
        $base = UrlGenerator::forCurrentRequest($this->request);
        $lang = $this->request->get('lang');
        if (is_string($lang) && $lang !== '') {
            return new UrlGenerator($base->with(['lang' => $lang]));
        }

        return $base;
    }

    private function limitsText(): string
    {
        return self::message(
            'LIMITS',
            'CSV or XLSX up to #SIZE# MB, #ROWS# data rows and #COLUMNS# columns. The first row contains the column headers.',
            [
                '#SIZE#' => (string) (self::MAX_FILE_BYTES / 1024 / 1024),
                '#ROWS#' => (string) $this->maxRows,
                '#COLUMNS#' => (string) self::MAX_COLUMNS,
            ],
        );
    }

    private static function previewText(string $value): string
    {
        return mb_strimwidth($value, 0, 60, '…');
    }

    private function alert(string $level, string $message): void
    {
        echo '<div class="ui-alert ui-alert-' . $level . ' adminkit-alert">'
            . '<span class="ui-alert-message">' . self::escape($message) . '</span></div>';
    }

    /** @param array<string,string> $replace */
    private static function label(string $key, string $fallback, array $replace = []): string
    {
        return self::escape(self::message($key, $fallback, $replace));
    }

    /** @param array<string,string> $replace */
    private static function message(string $key, string $fallback, array $replace = []): string
    {
        return LocalizedMessage::get(__FILE__, 'MB_ADMIN_KIT_SPREADSHEET_' . $key, $fallback, $replace);
    }

    private static function escape(string $value): string
    {
        return htmlspecialcharsbx($value);
    }
}
