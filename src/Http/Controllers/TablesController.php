<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Http\Controllers;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Http\ViewModels\ElementTypeIndexViewModel;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Hidden;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Table as TableControl;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\CopyAttribute;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Models\Edition;
use JustinHoltWeb\Legs\Models\RenderOptions;
use JustinHoltWeb\Legs\Models\TableData;
use JustinHoltWeb\Legs\Plugin;
use JustinHoltWeb\Legs\Services\Exporter;
use JustinHoltWeb\Legs\Services\Importer;
use JustinHoltWeb\Legs\Services\QuerySource;
use JustinHoltWeb\Legs\Services\Renderer;
use JustinHoltWeb\Legs\Services\Tables;
use JustinHoltWeb\Legs\Ui\Controls\GridControl;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * The table screens.
 *
 * Craft's own element index lists the library. A table is edited on a Ui screen rather than in
 * Craft's element editor: a spreadsheet needs the width of the page and a toolbar of its own, and
 * the autosave machinery has nothing useful to do with a grid that is posted as one document.
 *
 * Every route here sits behind `can:legs:viewTables` (routes/cp.php); writes check their own
 * permission on top.
 */
class TablesController
{
    use RespondsWithFlash;

    public function __construct(
        private readonly Tables $tables,
        private readonly QuerySource $querySource,
        private readonly Renderer $renderer,
    ) {}

    public function index(ElementIndexRequest $request): InertiaResponse
    {
        $canCreate = $this->tables->canCreate() && $this->user()->can(Plugin::PERMISSION_MANAGE);

        return Inertia::render('elements/Index', [new ElementTypeIndexViewModel(Table::class, $request)])
            ->with([
                'indexUrl' => $request->url(),
                'newElement' => $canCreate ? [
                    'label' => t('New table', category: 'legs'),
                    'href' => cp_url('legs/tables/new'),
                ] : null,
            ]);
    }

    public function create(Request $request): CpScreenResponse
    {
        $this->requirePermission(Plugin::PERMISSION_MANAGE);

        abort_unless($this->tables->canCreate(), 403, t('Legs Lite holds up to {max} tables.', ['max' => Edition::LITE_MAX_TABLES], category: 'legs'));

        $site = $this->site($request);
        $table = new Table;
        $table->siteId = $site->id;
        $table->setData(TableData::fromRows([['', '', ''], ['', '', ''], ['', '', '']], 1));
        $table->setOptions(Plugin::getInstance()->getSettings()->getDefaultRenderOptions());

        return $this->screen($table, $site);
    }

    public function edit(Request $request, int $tableId): CpScreenResponse
    {
        $site = $this->site($request);

        return $this->screen($this->table($tableId, $site), $site);
    }

    /**
     * The screen again, from what has been posted so far — the source choice is reactive, and
     * picking "an element query" reveals the query's settings.
     */
    public function refresh(Request $request): JsonResponse
    {
        $values = (array) $request->input('values', []);
        $site = Sites::getSiteById((int) ($values['siteId'] ?? 0)) ?? Sites::getPrimarySite();

        return response()->json([
            'ui' => app(UiResolver::class)->resolve($this->mainUi($values, Plugin::getInstance()->isPro()), new UiContext(values: $values, refreshable: true)),
            'site' => $site->handle,
        ]);
    }

    public function save(Request $request): Response
    {
        $this->requirePermission(Plugin::PERMISSION_MANAGE);

        $plugin = Plugin::getInstance();
        $isPro = $plugin->isPro();
        $site = Sites::getSiteById($request->integer('siteId')) ?? Sites::getPrimarySite();
        $this->requireEditableSite($site);

        $tableId = $request->integer('tableId');

        if ($tableId) {
            // Loaded *in the posted site*, so the save writes that site's content row and leaves
            // the others alone.
            $table = $this->table($tableId, $site);
        } else {
            $table = new Table;
            $table->siteId = $site->id;
        }

        $table->title = trim((string) $request->input('title', ''));
        $table->handle = trim((string) $request->input('handle', '')) ?: null;
        $table->caption = trim((string) $request->input('caption', '')) ?: null;
        $table->description = trim((string) $request->input('description', '')) ?: null;
        $table->source = in_array($request->input('source'), Table::SOURCES, true) ? (string) $request->input('source') : Table::SOURCE_MANUAL;

        if ($request->has('translationMethod')) {
            $table->translationMethod = in_array($request->input('translationMethod'), Table::TRANSLATION_METHODS, true)
                ? (string) $request->input('translationMethod')
                : Table::TRANSLATION_NONE;
        }

        $data = $request->input('grid', $request->input('data'));

        if (is_string($data)) {
            $table->setData($data);
        } elseif (is_array($data)) {
            $table->setData($data);
        }

        $table->setOptions(Edition::applyTo(RenderOptions::fromArray($this->postedOptions($request->input('options'))), $isPro));

        if ($table->source === Table::SOURCE_QUERY) {
            if (! Edition::allowsQueryTables($isPro)) {
                throw ValidationException::withMessages(['source' => t('Tables built from an element query are a Pro feature.', category: 'legs')]);
            }

            $config = $this->postedSourceConfig((array) $request->input('sourceConfig', []));

            if (isset($config['error'])) {
                throw ValidationException::withMessages(['sourceConfig.criteria' => $config['error']]);
            }

            $isAdmin = $this->user()->isAdmin();

            // Recorded with the config, so the queued rebuild — which runs as nobody — knows
            // whose rules the query was saved under.
            $config['trusted'] = $isAdmin;

            if (! $isAdmin && ($errors = $this->querySource->policyErrors($config)) !== []) {
                throw ValidationException::withMessages(['sourceConfig' => $errors]);
            }

            $table->setSourceConfig($config);
            $table->setData($this->querySource->build($config, $table->siteId));
        }

        if (! $this->tables->saveTable($table)) {
            throw ValidationException::withMessages($table->errors()->getMessages());
        }

        return $this->asSuccess(t('Table saved.', category: 'legs'), redirect: $this->editUrl($table, $site));
    }

    public function destroy(int $tableId): Response
    {
        $this->requirePermission(Plugin::PERMISSION_DELETE);

        $this->tables->deleteTable($this->table($tableId));

        return $this->asSuccess(t('Table deleted.', category: 'legs'), redirect: cp_url('legs/tables'));
    }

    public function duplicate(int $tableId): Response
    {
        $this->requirePermission(Plugin::PERMISSION_MANAGE);

        if (! $this->tables->canCreate()) {
            return $this->asFailure(t('Legs Lite holds up to {max} tables.', ['max' => Edition::LITE_MAX_TABLES], category: 'legs'));
        }

        try {
            $copy = $this->tables->duplicate($this->table($tableId));
        } catch (Throwable $e) {
            return $this->asFailure(t('Couldn’t duplicate the table.', category: 'legs').' '.$e->getMessage());
        }

        return $this->asSuccess(t('Table duplicated.', category: 'legs'), redirect: cp_url("legs/tables/{$copy->id}"));
    }

    public function rebuild(Request $request, int $tableId): Response
    {
        $this->requirePermission(Plugin::PERMISSION_MANAGE);

        abort_unless(Edition::allowsQueryTables(Plugin::getInstance()->isPro()), 403, t('Tables built from an element query are a Pro feature.', category: 'legs'));

        $site = $this->site($request);
        $table = $this->table($tableId, $site);
        $this->tables->pointAtSite($table, (int) $site->id);

        if (! $this->querySource->refresh($table)) {
            return $this->asFailure(t('Couldn’t refresh the table.', category: 'legs'));
        }

        return $this->asSuccess(t('Table refreshed.', category: 'legs'), redirect: $this->editUrl($table, $site));
    }

    /**
     * A small screen of its own: a file input can't live in a Ui form, and the table screen's
     * form already posts somewhere else.
     */
    public function importScreen(Request $request, int $tableId): CpScreenResponse
    {
        $this->requirePermission(Plugin::PERMISSION_MANAGE);

        $site = $this->site($request);
        $table = $this->table($tableId, $site);

        return new CpScreenResponse()
            ->title(t('Replace “{title}” from a file', ['title' => $table->title], category: 'legs'))
            ->crumbs([
                new ActionItem()->label(t('Tables', category: 'legs'))->href(cp_url('legs/tables')),
                new ActionItem()->label((string) $table->title)->href($this->editUrl($table, $site)),
            ])
            ->contentTemplate('legs/_import', [
                'table' => $table,
                'site' => $site,
                'action' => cp_url("legs/tables/{$table->id}/import"),
                'isPro' => Plugin::getInstance()->isPro(),
            ]);
    }

    public function import(Request $request, int $tableId): Response
    {
        $this->requirePermission(Plugin::PERMISSION_MANAGE);

        $site = Sites::getSiteById($request->integer('siteId')) ?? Sites::getPrimarySite();
        $this->requireEditableSite($site);
        $table = $this->table($tableId, $site);
        $this->tables->pointAtSite($table, (int) $site->id);

        $file = $request->file('file');

        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            return $this->asFailure(t('No file was uploaded.', category: 'legs'));
        }

        try {
            $data = app(Importer::class)->fromFile($file->getRealPath(), $file->getClientOriginalName(), max(0, $request->integer('headerRows', 1)));
        } catch (Throwable $e) {
            return $this->asFailure($e->getMessage());
        }

        $table->setData($data);
        $table->source = Table::SOURCE_IMPORT;

        if (! $this->tables->saveTable($table)) {
            return $this->asFailure(t('Couldn’t save table.', category: 'legs').' '.implode(' ', $table->errors()->all()));
        }

        return $this->asSuccess(t('Imported {rows} rows.', ['rows' => $data->getRowCount()], category: 'legs'), redirect: $this->editUrl($table, $site));
    }

    public function export(Request $request, int $tableId, string $format = 'csv'): Response
    {
        $table = $this->table($tableId, $this->site($request));
        $exporter = app(Exporter::class);

        try {
            return match ($format) {
                'json' => $this->download($exporter->toJson($table), $exporter->filename($table, 'json'), 'application/json'),
                'html' => $this->download($exporter->toHtml($table), $exporter->filename($table, 'html'), 'text/html'),
                'xlsx' => $this->download(
                    $exporter->xlsxContents($table),
                    $exporter->filename($table, 'xlsx'),
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ),
                default => $this->download($exporter->toCsv($table->getData()), $exporter->filename($table, 'csv'), 'text/csv'),
            };
        } catch (Throwable $e) {
            return $this->asFailure($e->getMessage());
        }
    }

    // The screen
    // -------------------------------------------------------------------------

    private function screen(Table $table, Site $site): CpScreenResponse
    {
        $plugin = Plugin::getInstance();
        $isPro = $plugin->isPro();
        $user = $this->user();
        $isNew = ! $table->id;
        $canEdit = $user->can(Plugin::PERMISSION_MANAGE);
        $title = $isNew ? t('New table', category: 'legs') : $table->getUiLabel();

        $values = $this->values($table, $site);
        $context = new UiContext(values: $values, refreshable: true);

        $crumbs = [
            new ActionItem()->label(t('Tables', category: 'legs'))->href(cp_url('legs/tables')),
        ];

        $editableSites = Sites::getEditableSites();

        if (Sites::isMultiSite() && $editableSites->count() > 1) {
            // The site the grid below belongs to, as the element editor's site menu does it.
            $crumbs[] = new ActionItem()->label((string) $site->getName())->items(
                $editableSites->map(fn (Site $s) => new ActionItem()
                    ->label((string) $s->getName())
                    ->href($isNew ? cp_url('legs/tables/new', ['site' => $s->handle]) : $this->editUrl($table, $s))
                    ->selected($s->id === $site->id))->values()->all(),
            );
        }

        $response = new CpScreenResponse()
            ->title($title)
            ->crumbs($crumbs)
            ->redirectUrl(cp_url('legs/tables'))
            ->ui($this->mainUi($values, $isPro), $context, [
                ...($canEdit ? ['submit' => ['method' => 'post', 'url' => cp_url('legs/tables')]] : []),
                'refreshUrl' => cp_url('legs/tables/ui'),
                'sidebarUi' => app(UiResolver::class)->resolve($this->sidebarUi($table, $site, $isPro), $context),
            ]);

        if ($isNew) {
            return $response;
        }

        foreach (['csv' => 'CSV', 'json' => 'JSON', 'html' => 'HTML'] + ($isPro ? ['xlsx' => 'XLSX'] : []) as $format => $label) {
            $response->addAltAction(t('Download {format}', ['format' => $label], category: 'legs'), [
                'href' => cp_url("legs/tables/{$table->id}/export/{$format}", ['site' => $site->handle]),
            ]);
        }

        if ($canEdit) {
            $response->addAltAction(t('Replace from a file…', category: 'legs'), [
                'href' => cp_url("legs/tables/{$table->id}/import", ['site' => $site->handle]),
            ]);

            if ($table->source === Table::SOURCE_QUERY && $isPro) {
                $response->addAltAction(t('Refresh now', category: 'legs'), [
                    'action' => [
                        'type' => 'http',
                        'method' => 'POST',
                        'url' => cp_url("legs/tables/{$table->id}/refresh", ['site' => $site->handle]),
                    ],
                ]);
            }

            $response->addAltAction(t('Duplicate', category: 'legs'), [
                'action' => [
                    'type' => 'http',
                    'method' => 'POST',
                    'url' => cp_url("legs/tables/{$table->id}/duplicate"),
                ],
            ]);
        }

        if ($user->can(Plugin::PERMISSION_DELETE)) {
            $response->addAltAction(t('Delete', category: 'legs'), [
                'variant' => 'danger',
                'action' => [
                    'type' => 'http',
                    'method' => 'DELETE',
                    'url' => cp_url("legs/tables/{$table->id}"),
                    'confirm' => t('Delete this table? Any embed of it will stop rendering.', category: 'legs'),
                ],
            ]);
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function values(Table $table, Site $site): array
    {
        $options = $table->getOptions()->toArray();
        $options['defaultSortColumn'] = $options['defaultSortColumn'] === null ? '' : (string) $options['defaultSortColumn'];
        $config = $table->getSourceConfig() ?? [];

        return [
            'tableId' => $table->id,
            'siteId' => $site->id,
            'title' => $table->title,
            'handle' => $table->handle,
            'caption' => $table->caption,
            'description' => $table->description,
            // Not `data`: the CP's form object has a `data()` method, and a field of that name
            // shadows it, so the screen can no longer submit.
            'grid' => $this->renderer->forEditing($table->getData())->toArray(),
            'source' => $table->source,
            'translationMethod' => $table->translationMethod,
            'options' => $options,
            'sourceConfig' => [
                'elementType' => QuerySource::elementType($config['elementType'] ?? null),
                'criteria' => json_encode($config['criteria'] ?? (object) [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'columns' => array_values((array) ($config['columns'] ?? [])),
                'includeHeader' => (bool) ($config['includeHeader'] ?? true),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function mainUi(array $values, bool $isPro): Ui
    {
        $isQuery = ($values['source'] ?? null) === Table::SOURCE_QUERY;

        $nodes = [
            Field::make(null, Hidden::make('tableId')),
            Field::make(null, Hidden::make('siteId')),
            Field::make(t('Name', category: 'legs'), Text::make('title'))->required(),
            Field::make(t('Handle', category: 'legs'), Text::make('handle')->monospace())
                ->instructions(t('Used by the embed code and by `craft.legs.render()`. Leave blank to generate one from the name.', category: 'legs')),
            Field::make(t('Caption', category: 'legs'), Text::make('caption'))
                ->instructions(t('Rendered as the table’s `<caption>`. Screen readers announce it before the data.', category: 'legs')),
            Field::make(t('Grid', category: 'legs'), GridControl::make('grid')->pro($isPro)),
            Field::make(t('Notes', category: 'legs'), Textarea::make('description')->rows(2))
                ->instructions(t('For whoever edits this next. Never rendered.', category: 'legs')),
        ];

        if (! $isPro) {
            return Ui::make([...$nodes, Field::make(null, Hidden::make('source'))]);
        }

        return Ui::make([
            ...$nodes,
            Heading::make('legs-source', t('Built from an element query', category: 'legs')),
            Field::make(t('Source', category: 'legs'), Choice::make('source')->withoutPlaceholder()->reactive()->options([
                ['label' => t('Hand-edited', category: 'legs'), 'value' => Table::SOURCE_MANUAL],
                ['label' => t('Imported', category: 'legs'), 'value' => Table::SOURCE_IMPORT],
                ['label' => t('An element query', category: 'legs'), 'value' => Table::SOURCE_QUERY],
            ])),
            Callout::make('legs-query-warning', t('The grid is rebuilt from the query — anything typed into it by hand is replaced.', category: 'legs'))
                ->variant('warning'),
            Field::make(t('Element type', category: 'legs'), Choice::make(['sourceConfig', 'elementType'])->withoutPlaceholder()->options($this->elementTypeOptions()))
                ->visible($isQuery),
            Field::make(t('Criteria', category: 'legs'), Textarea::make(['sourceConfig', 'criteria'])->rows(4)->monospace())
                ->instructions(t('Element query parameters as JSON, e.g. `{"section": "products", "orderBy": "title asc", "limit": 200}`.', category: 'legs'))
                ->visible($isQuery),
            Field::make(t('Columns', category: 'legs'), TableControl::make(['sourceConfig', 'columns'])
                ->columns([
                    'label' => ['heading' => t('Heading', category: 'legs'), 'type' => 'singleline'],
                    'type' => ['heading' => t('Reads', category: 'legs'), 'type' => 'select', 'options' => [
                        ['label' => t('An attribute', category: 'legs'), 'value' => QuerySource::TYPE_ATTRIBUTE],
                        ['label' => t('A custom field', category: 'legs'), 'value' => QuerySource::TYPE_FIELD],
                        ['label' => t('An object template', category: 'legs'), 'value' => QuerySource::TYPE_TEMPLATE],
                    ]],
                    'value' => ['heading' => t('Value', category: 'legs'), 'type' => 'singleline', 'code' => true],
                ])
                ->allowAdd()->allowDelete()->allowReorder()
                ->addRowLabel(t('Add a column', category: 'legs')))
                ->instructions(t('One row per column of the table.', category: 'legs'))
                ->visible($isQuery),
            Field::make(t('Include a header row', category: 'legs'), Lightswitch::make(['sourceConfig', 'includeHeader']))
                ->visible($isQuery),
        ]);
    }

    private function sidebarUi(Table $table, Site $site, bool $isPro): Ui
    {
        $data = $table->getData();
        $columnOptions = [['label' => t('Nothing — keep the entered order', category: 'legs'), 'value' => '']];

        for ($i = 0; $i < $data->getColCount(); $i++) {
            $columnOptions[] = [
                'label' => $data->columnLabel($i) ?: t('Column {n}', ['n' => $i + 1], category: 'legs'),
                'value' => (string) $i,
            ];
        }

        $exportPath = Plugin::getInstance()->getSettings()->normalizedExportPath();
        $nodes = [];

        if (Sites::isMultiSite()) {
            $nodes[] = Field::make(t('Content', category: 'legs'), Choice::make('translationMethod')->withoutPlaceholder()->options([
                ['label' => t('The same on all sites', category: 'legs'), 'value' => Table::TRANSLATION_NONE],
                ['label' => t('Translated per site', category: 'legs'), 'value' => Table::TRANSLATION_SITE],
            ]))->instructions($table->getIsTranslatable()
                ? t('You are editing the {site} version.', ['site' => $site->getName()], category: 'legs')
                : t('Saving copies this grid to every site.', category: 'legs'));
        }

        $pro = fn (string $text) => $isPro ? $text : t('Pro', category: 'legs');
        // Lite shows what Pro adds, switched off and read-only.
        $proMode = $isPro ? ControlMode::Editable : ControlMode::ReadOnly;

        $nodes = [
            ...$nodes,
            Field::make(t('Sortable', category: 'legs'), Lightswitch::make(['options', 'sortable']))
                ->instructions(t('Visitors sort by clicking a column heading.', category: 'legs')),
            Field::make(t('Sort by default', category: 'legs'), Choice::make(['options', 'defaultSortColumn'])->withoutPlaceholder()->options($columnOptions)),
            Field::make(t('Direction', category: 'legs'), Choice::make(['options', 'defaultSortDir'])->withoutPlaceholder()->options([
                ['label' => t('Ascending', category: 'legs'), 'value' => 'asc'],
                ['label' => t('Descending', category: 'legs'), 'value' => 'desc'],
            ])),
            Field::make(t('Searchable', category: 'legs'), Lightswitch::make(['options', 'searchable'])->mode($proMode))
                ->instructions($pro(t('Adds a box that filters rows as the visitor types.', category: 'legs'))),
            Field::make(t('Paginate', category: 'legs'), Lightswitch::make(['options', 'paginate'])->mode($proMode))
                ->instructions($isPro ? null : t('Pro', category: 'legs')),
            Field::make(t('Rows per page', category: 'legs'), Number::make(['options', 'perPage'])->min(1)->size(4)),
            Field::make(t('When it is too wide', category: 'legs'), Choice::make(['options', 'responsive'])->withoutPlaceholder()->options([
                ['label' => t('Scroll sideways', category: 'legs'), 'value' => RenderOptions::RESPONSIVE_SCROLL],
                ['label' => t('Stack each row', category: 'legs').($isPro ? '' : ' (Pro)'), 'value' => RenderOptions::RESPONSIVE_STACK, 'disabled' => ! $isPro],
                ['label' => t('Nothing', category: 'legs'), 'value' => RenderOptions::RESPONSIVE_NONE],
            ])),
            Field::make(t('Striped rows', category: 'legs'), Lightswitch::make(['options', 'striped'])),
            Field::make(t('Highlight on hover', category: 'legs'), Lightswitch::make(['options', 'hover'])),
            Field::make(t('Cell borders', category: 'legs'), Lightswitch::make(['options', 'bordered'])),
            Field::make(t('Compact', category: 'legs'), Lightswitch::make(['options', 'compact'])),
            Field::make(t('Sticky header', category: 'legs'), Lightswitch::make(['options', 'stickyHeader'])),
            Field::make(t('Evaluate formulas', category: 'legs'), Lightswitch::make(['options', 'formulas'])->mode($proMode))
                ->instructions($pro(t('Cells starting with `=` are calculated when the table renders.', category: 'legs'))),
            Field::make(t('Downloadable', category: 'legs'), Lightswitch::make(['options', 'downloadable']))
                ->instructions($exportPath
                    ? t('Lets visitors download this table from {path}.', ['path' => '`/'.$exportPath.'/'.($table->handle ?: 'handle').'/csv`'], category: 'legs')
                    : t('The front-end download route is turned off in the plugin settings.', category: 'legs')),
            Field::make(t('CSS class', category: 'legs'), Text::make(['options', 'class'])->monospace()),
        ];

        if ($table->id) {
            $nodes[] = Heading::make('legs-embed', t('Embed code', category: 'legs'));
            $nodes[] = CopyAttribute::make('legs-embed-code', $table->getEmbedCode());

            $facts = [t('{rows} × {cols}', ['rows' => $data->getRowCount(), 'cols' => $data->getColCount()], category: 'legs')];

            if ($table->lastRefreshedAt) {
                $facts[] = t('Last refreshed {date}', ['date' => $table->lastRefreshedAt->format('Y-m-d H:i')], category: 'legs');
            }

            $nodes[] = MarkdownContent::make('legs-facts', implode("  \n", $facts));
        }

        return Ui::make($nodes);
    }

    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function postedOptions(mixed $posted): array
    {
        $posted = is_array($posted) ? $posted : [];

        if (($posted['defaultSortColumn'] ?? null) === '') {
            $posted['defaultSortColumn'] = null;
        }

        return $posted;
    }

    /**
     * @param  array<string, mixed>  $posted
     * @return array<string, mixed>
     */
    private function postedSourceConfig(array $posted): array
    {
        $columns = [];

        foreach ((array) ($posted['columns'] ?? []) as $column) {
            if (! is_array($column) || trim((string) ($column['value'] ?? '')) === '') {
                continue;
            }

            $columns[] = [
                'label' => trim((string) ($column['label'] ?? '')) ?: trim((string) $column['value']),
                'type' => in_array($column['type'] ?? null, [QuerySource::TYPE_ATTRIBUTE, QuerySource::TYPE_FIELD, QuerySource::TYPE_TEMPLATE], true)
                    ? $column['type']
                    : QuerySource::TYPE_ATTRIBUTE,
                'value' => trim((string) $column['value']),
            ];
        }

        $criteria = $posted['criteria'] ?? [];

        if (is_string($criteria)) {
            $criteria = trim($criteria) === '' ? [] : json_decode($criteria, true);

            if (! is_array($criteria)) {
                return ['error' => t('The criteria aren’t valid JSON.', category: 'legs')];
            }
        }

        return [
            'elementType' => QuerySource::elementType($posted['elementType'] ?? null),
            'criteria' => is_array($criteria) ? $criteria : [],
            'columns' => $columns,
            'includeHeader' => filter_var($posted['includeHeader'] ?? true, FILTER_VALIDATE_BOOL),
        ];
    }

    /** @return list<array{label: string, value: string}> */
    private function elementTypeOptions(): array
    {
        $options = [];
        $isAdmin = $this->user()->isAdmin();

        foreach (Elements::getAllElementTypes() as $class) {
            if ($class === Table::class || ! is_subclass_of($class, ElementInterface::class)) {
                continue;
            }

            // Users, addresses and third-party elements are an admin's to query.
            if (! $isAdmin && ! in_array($class, QuerySource::CONTENT_ELEMENT_TYPES, true)) {
                continue;
            }

            $options[] = ['label' => $class::pluralDisplayName(), 'value' => $class];
        }

        usort($options, static fn (array $a, array $b) => strcmp($a['label'], $b['label']));

        return $options;
    }

    private function table(int $tableId, ?Site $site = null): Table
    {
        $table = $this->tables->getTableById($tableId, $site?->id);

        abort_unless($table !== null, 404, 'Table not found');

        if ($site) {
            // The lookup falls back to another site when this one has no row yet — fine for
            // reading, dangerous for writing: without this the save would land on whichever site
            // answered, quietly overwriting *that* site's grid with this one's edits.
            $this->tables->pointAtSite($table, (int) $site->id);
        }

        return $table;
    }

    /**
     * The site the screen is for: `?site=`, or the primary one — and one the user may edit.
     */
    private function site(Request $request): Site
    {
        $handle = $request->query('site');
        $site = is_string($handle) && $handle !== '' ? Sites::getSiteByHandle($handle) : Sites::getPrimarySite();

        abort_unless($site !== null, 404, 'Site not found');
        $this->requireEditableSite($site);

        return $site;
    }

    private function requireEditableSite(Site $site): void
    {
        // Asked for a site they cannot edit — say so, rather than quietly showing another.
        abort_unless(
            Sites::getEditableSites()->contains(fn (Site $s) => $s->id === $site->id),
            403,
            'You are not permitted to edit content in this site.',
        );
    }

    private function editUrl(Table $table, Site $site): string
    {
        return cp_url("legs/tables/{$table->id}", Sites::isMultiSite() ? ['site' => $site->handle] : []);
    }

    private function download(string $contents, string $filename, string $mimeType): Response
    {
        return response($contents, 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'attachment; filename="'.addcslashes($filename, '"\\').'"',
        ]);
    }

    private function requirePermission(string $permission): void
    {
        abort_unless($this->user()->can($permission), 403);
    }

    private function user(): CraftUser
    {
        return currentUser() ?? abort(403);
    }
}
