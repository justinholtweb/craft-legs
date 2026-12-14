<?php

namespace justinholtweb\legs\mcp;

use Craft;
use craft\elements\User;
use craft\mcp\attributes\RequiresPermission;
use craft\mcp\McpActor;
use craft\models\Site;
use justinholtweb\legs\elements\db\TableQuery;
use justinholtweb\legs\elements\Table;
use justinholtweb\legs\models\Edition;
use justinholtweb\legs\models\RenderOptions;
use justinholtweb\legs\models\TableData;
use justinholtweb\legs\Plugin;
use justinholtweb\legs\services\QuerySource;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Throwable;

/**
 * Legs' tools for Craft's MCP server (Craft 5.12.1+; registered by Plugin::registerMcp()).
 *
 * The split follows the control panel's permissions: *View tables* reads the library, *Create and
 * edit tables* writes it, *Delete tables* deletes. Every tool re-checks its permission against
 * the MCP actor on top of the discovery filter, and every write goes through the same service
 * calls as the CP — so the Lite limit, the edition downgrade, the handle rules and the query-table
 * trust policy hold for an agent exactly as they do for a person.
 *
 * Plugin services are reached through Plugin::getInstance(): the MCP container would autowire
 * fresh, unconfigured instances if they were constructor arguments.
 *
 * Tool names and schemas are final — public approvals are stored by name — and shared with
 * Legs 6, so an agent's calls work the same on either.
 */
class LegsTools
{
    /** Sent to every client on connect, through `AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS`. */
    public const SERVER_INSTRUCTIONS = 'Tables (Legs): list the library with legs_tables_list and read one with legs_table_get. To show a library table in rich text (CKEditor, Redactor or any HTML field), insert its richText markup — <div class="legs-embed" data-legs-handle="HANDLE">{legs:HANDLE:render}</div> — which is what the editor’s table button inserts; the {legs:…} reference tag renders the table wherever the content is output. A Legs field in reference mode takes table IDs; in inline mode it takes {data: {cells, headerRows, footerRows}, options, caption} (see elements_field_schema).';

    private const SOURCE_FILTER = [Table::SOURCE_MANUAL, Table::SOURCE_IMPORT, Table::SOURCE_QUERY, null];

    private const IMPORT_FORMATS = ['csv', 'tsv', 'json', 'html'];

    private const EXPORT_FORMATS = ['csv', 'json', 'html', 'grid'];

    public function __construct(private McpActor $actor)
    {
    }

    // Reading
    // -------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'legs_tables_list',
        description: 'Lists the tables in the Legs library, A–Z by name: handle, name, size, how each was built, and the embed code. Use legs_table_get for one table’s cells and options.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    public function listTables(
        #[Schema(description: 'Search names, handles, captions and cell text.')]
        ?string $search = null,
        #[Schema(enum: self::SOURCE_FILTER, description: 'Only tables built this way: manual (hand-edited), import, or query (built from an element query).')]
        ?string $source = null,
        #[Schema(minimum: 1, description: 'The site whose content to describe. Defaults to the primary site.')]
        ?int $siteId = null,
        #[Schema(minimum: 1, maximum: 100)]
        int $limit = 50,
        #[Schema(minimum: 0)]
        int $offset = 0,
    ): array {
        $user = $this->user();
        $site = $this->site($siteId, $user);

        /** @var TableQuery $query */
        $query = Table::find()->siteId($site->id)->status(null)->orderBy(['elements_sites.title' => SORT_ASC]);

        if ($source !== null && $source !== '') {
            $query->source($source);
        }

        if ($search !== null && trim($search) !== '') {
            $query->search(trim($search));
        }

        $total = (int)(clone $query)->count();
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);

        /** @var Table[] $tables */
        $tables = $query->limit($limit)->offset($offset)->all();
        $next = $offset + count($tables);

        return [
            'total' => $total,
            'count' => count($tables),
            'nextOffset' => $next < $total ? $next : null,
            'tables' => array_map(fn(Table $table) => $this->summary($table), $tables),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'legs_table_get',
        description: 'Reads one table: its cells exactly as stored (data.cells, row by row, with headerRows/footerRows counts, column and row options and merges), its presentation options, and how to use it — embedCode for a template or ref tag, richText for a rich-text field, twig for a template. Query-built tables also report their query. Pass the result’s data and options keys straight back to legs_table_update.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    public function getTable(
        #[Schema(minLength: 1, description: 'The table’s handle or ID.')]
        string $table,
        #[Schema(minimum: 1, description: 'The site whose content to read (translated tables differ per site). Defaults to the primary site.')]
        ?int $siteId = null,
    ): array {
        $user = $this->user();

        return $this->detail($this->table($table, $this->site($siteId, $user), false), $user);
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'legs_table_export',
        description: 'A table in a portable format. csv: plain cell text. json: the lossless round-trip document legs_table_import reads back. html: the table rendered by the site’s table template, as a visitor would get it. grid: what the renderer shows — hidden rows and columns left out, merges as colspan/rowspan, formulas evaluated, cell HTML sanitized.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    public function exportTable(
        #[Schema(minLength: 1, description: 'The table’s handle or ID.')]
        string $table,
        #[Schema(enum: self::EXPORT_FORMATS)]
        string $format = 'csv',
        #[Schema(minimum: 1)]
        ?int $siteId = null,
        #[Schema(description: 'For html and grid: presentation overrides in embed syntax, e.g. compact,perPage=10,!striped.')]
        ?string $options = null,
    ): array {
        $user = $this->user();
        $model = $this->table($table, $this->site($siteId, $user), false);
        $plugin = Plugin::getInstance();
        $overrides = RenderOptions::parseEmbedOptions((string)$options);

        return match ($format) {
            'json' => ['format' => 'json', 'handle' => $model->handle, 'content' => $plugin->exporter->toJson($model)],
            'html' => ['format' => 'html', 'handle' => $model->handle, 'content' => (string)$model->render($overrides)],
            'grid' => ['format' => 'grid', 'handle' => $model->handle, 'grid' => $this->grid($model, $overrides)],
            'csv' => ['format' => 'csv', 'handle' => $model->handle, 'content' => $plugin->exporter->toCsv($model->getData())],
            default => throw new ToolCallException('Format must be one of: ' . implode(', ', self::EXPORT_FORMATS) . '.'),
        };
    }

    // Writing
    // -------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'legs_table_create',
        description: 'Adds a table to the library and returns it as legs_table_get does. Give the grid as cells (rows of strings, header row first), or a query to build it from an element query (Pro). The handle is generated from the title when omitted. Legs Lite holds up to 3 library tables.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    #[RequiresPermission(Plugin::PERMISSION_MANAGE)]
    public function createTable(
        #[Schema(minLength: 1, maxLength: 255)]
        string $title,
        #[Schema(pattern: '^[a-zA-Z][a-zA-Z0-9_\\-]*$', maxLength: 200, description: 'Letters, numbers, dashes and underscores, starting with a letter. Used by {legs:HANDLE:render} and craft.legs.render(). Generated from the title when omitted.')]
        ?string $handle = null,
        #[Schema(definition: Schemas::CELLS)]
        ?array $cells = null,
        #[Schema(minimum: 0, description: 'How many leading rows are header rows (<thead>). Default 1.')]
        ?int $headerRows = null,
        #[Schema(minimum: 0, description: 'How many trailing rows are footer rows (<tfoot>). Default 0.')]
        ?int $footerRows = null,
        #[Schema(definition: Schemas::COLUMNS)]
        ?array $columns = null,
        #[Schema(definition: Schemas::ROWS)]
        ?array $rows = null,
        #[Schema(definition: Schemas::MERGES)]
        ?array $merges = null,
        #[Schema(description: 'The <caption>, announced by screen readers before the data.')]
        ?string $caption = null,
        #[Schema(description: 'Notes for editors. Never rendered.')]
        ?string $description = null,
        #[Schema(definition: Schemas::OPTIONS)]
        ?array $options = null,
        #[Schema(definition: Schemas::QUERY)]
        ?array $query = null,
        #[Schema(enum: [Table::TRANSLATION_NONE, Table::TRANSLATION_SITE, null], description: 'none: one grid copied to every site (default). site: each site has its own grid.')]
        ?string $translationMethod = null,
        #[Schema(minimum: 1, description: 'The site to create it in. Defaults to the primary site.')]
        ?int $siteId = null,
    ): array {
        $user = $this->user(Plugin::PERMISSION_MANAGE);
        $site = $this->site($siteId, $user);
        $plugin = Plugin::getInstance();

        if (!$plugin->tables->canCreate()) {
            throw new ToolCallException(sprintf('Legs Lite holds up to %d tables. Upgrade to Pro for unlimited tables.', Edition::LITE_MAX_TABLES));
        }

        $table = new Table();
        $table->siteId = $site->id;
        $table->title = $title;
        $table->handle = $handle !== null && $handle !== '' ? $handle : null;
        $table->caption = $caption;
        $table->description = $description;
        $table->translationMethod = $translationMethod ?? Table::TRANSLATION_NONE;
        $table->setData(TableData::fromRows([['', '', ''], ['', '', ''], ['', '', '']], 1));
        $table->setOptions($plugin->getSettings()->getDefaultRenderOptions());

        $this->applyGrid($table, compact('cells', 'headerRows', 'footerRows', 'columns', 'rows', 'merges'));
        $this->applyOptions($table, $options);

        if ($query !== null) {
            $this->applyQuery($table, $query, $user);
        }

        $this->save($table);

        return $this->detail($table, $user);
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'legs_table_update',
        description: 'Changes a table. Only what you pass changes: cells replaces the whole grid (keeping column options where columns still exist); options are merged into the current ones. For a translated table this edits one site’s grid (siteId); for a shared one the grid is copied to every site. A query-built table’s grid comes from its query, so change the query (or set source to manual) rather than its cells.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    #[RequiresPermission(Plugin::PERMISSION_MANAGE)]
    public function updateTable(
        #[Schema(minLength: 1, description: 'The table’s handle or ID.')]
        string $table,
        #[Schema(minimum: 1, description: 'The site to edit. Defaults to the primary site.')]
        ?int $siteId = null,
        #[Schema(minLength: 1, maxLength: 255)]
        ?string $title = null,
        #[Schema(pattern: '^[a-zA-Z][a-zA-Z0-9_\\-]*$', maxLength: 200, description: 'Renaming a handle breaks every embed and template that uses the old one.')]
        ?string $handle = null,
        #[Schema(definition: Schemas::CELLS)]
        ?array $cells = null,
        #[Schema(minimum: 0)]
        ?int $headerRows = null,
        #[Schema(minimum: 0)]
        ?int $footerRows = null,
        #[Schema(definition: Schemas::COLUMNS)]
        ?array $columns = null,
        #[Schema(definition: Schemas::ROWS)]
        ?array $rows = null,
        #[Schema(definition: Schemas::MERGES)]
        ?array $merges = null,
        ?string $caption = null,
        ?string $description = null,
        #[Schema(definition: Schemas::OPTIONS)]
        ?array $options = null,
        #[Schema(definition: Schemas::QUERY)]
        ?array $query = null,
        #[Schema(enum: [Table::SOURCE_MANUAL, Table::SOURCE_IMPORT, Table::SOURCE_QUERY, null], description: 'Set to manual to stop rebuilding a query table and keep its current grid for hand-editing. Setting query switches a table to query.')]
        ?string $source = null,
        #[Schema(enum: [Table::TRANSLATION_NONE, Table::TRANSLATION_SITE, null])]
        ?string $translationMethod = null,
    ): array {
        $user = $this->user(Plugin::PERMISSION_MANAGE);
        $model = $this->table($table, $this->site($siteId, $user), true);
        $grid = compact('cells', 'headerRows', 'footerRows', 'columns', 'rows', 'merges');

        if ($model->source === Table::SOURCE_QUERY && $query === null && $source !== Table::SOURCE_MANUAL
            && array_filter($grid, static fn($value) => $value !== null) !== []
        ) {
            throw new ToolCallException('This table is built from an element query, so its grid is rebuilt from the query and your cells would be replaced. Change the query, or pass source: "manual" to keep the current grid and edit it by hand.');
        }

        if ($title !== null) {
            $model->title = $title;
        }

        if ($handle !== null) {
            $model->handle = $handle !== '' ? $handle : null;
        }

        if ($caption !== null) {
            $model->caption = $caption !== '' ? $caption : null;
        }

        if ($description !== null) {
            $model->description = $description !== '' ? $description : null;
        }

        if ($translationMethod !== null) {
            $model->translationMethod = $translationMethod;
        }

        if ($source !== null && $source !== Table::SOURCE_QUERY) {
            $model->source = $source;
        }

        $this->applyGrid($model, $grid);
        $this->applyOptions($model, $options);

        if ($query !== null) {
            $this->applyQuery($model, $query, $user);
        } elseif ($source === Table::SOURCE_QUERY) {
            if (!$model->getSourceConfig()) {
                throw new ToolCallException('Pass a query to build this table from.');
            }

            $this->applyQuery($model, $model->getSourceConfig(), $user);
        }

        $this->save($model);

        return $this->detail($model, $user);
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'legs_table_import',
        description: 'Replaces a table’s grid from text: CSV or TSV (delimiter sniffed), the JSON document legs_table_export writes, or HTML containing a <table>. Marks the table as imported. Returns the table as legs_table_get does.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    #[RequiresPermission(Plugin::PERMISSION_MANAGE)]
    public function importTable(
        #[Schema(minLength: 1, description: 'The table’s handle or ID.')]
        string $table,
        #[Schema(minLength: 1, maxLength: 5000000, description: 'The file’s contents.')]
        string $content,
        #[Schema(enum: self::IMPORT_FORMATS)]
        string $format = 'csv',
        #[Schema(minimum: 0, description: 'How many leading rows are header rows. Default 1. A JSON document’s own headerRows wins.')]
        int $headerRows = 1,
        #[Schema(minimum: 1)]
        ?int $siteId = null,
    ): array {
        $user = $this->user(Plugin::PERMISSION_MANAGE);
        $model = $this->table($table, $this->site($siteId, $user), true);
        $importer = Plugin::getInstance()->importer;

        try {
            $data = match ($format) {
                'json' => $importer->fromJson($content, $headerRows),
                'html' => $importer->fromHtml($content, $headerRows),
                'tsv' => $importer->fromCsv($content, $headerRows, "\t"),
                'csv' => $importer->fromCsv($content, $headerRows),
                default => throw new ToolCallException('Format must be one of: ' . implode(', ', self::IMPORT_FORMATS) . '.'),
            };
        } catch (ToolCallException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ToolCallException($e->getMessage());
        }

        $model->setData($data);
        $model->source = Table::SOURCE_IMPORT;
        $this->save($model);

        return $this->detail($model, $user);
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'legs_table_duplicate',
        description: 'Copies a table, grid and options included, under a new handle. Returns the copy as legs_table_get does.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    #[RequiresPermission(Plugin::PERMISSION_MANAGE)]
    public function duplicateTable(
        #[Schema(minLength: 1, description: 'The table’s handle or ID.')]
        string $table,
        #[Schema(minLength: 1, maxLength: 255, description: 'A name for the copy. Defaults to “<name> copy”.')]
        ?string $title = null,
    ): array {
        $user = $this->user(Plugin::PERMISSION_MANAGE);
        $plugin = Plugin::getInstance();

        if (!$plugin->tables->canCreate()) {
            throw new ToolCallException(sprintf('Legs Lite holds up to %d tables. Upgrade to Pro for unlimited tables.', Edition::LITE_MAX_TABLES));
        }

        $model = $this->table($table, $this->site(null, $user), false);

        try {
            $copy = $plugin->tables->duplicate($model);
        } catch (Throwable $e) {
            throw new ToolCallException('Couldn’t duplicate the table: ' . $e->getMessage());
        }

        if ($copy === null) {
            throw new ToolCallException('Couldn’t duplicate the table.');
        }

        if ($title !== null && $title !== '') {
            $copy->title = $title;
            $this->save($copy);
        }

        return $this->detail($copy, $user);
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'legs_table_refresh',
        description: 'Rebuilds a query-built table from its element query now (Pro), rather than waiting for the next element save or scheduled refresh. Returns the table as legs_table_get does.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    #[RequiresPermission(Plugin::PERMISSION_MANAGE)]
    public function refreshTable(
        #[Schema(minLength: 1, description: 'The table’s handle or ID.')]
        string $table,
        #[Schema(minimum: 1)]
        ?int $siteId = null,
    ): array {
        $user = $this->user(Plugin::PERMISSION_MANAGE);
        $plugin = Plugin::getInstance();

        if (!Edition::allowsQueryTables($plugin->isPro())) {
            throw new ToolCallException('Tables built from an element query are a Pro feature.');
        }

        $model = $this->table($table, $this->site($siteId, $user), true);

        if ($model->source !== Table::SOURCE_QUERY) {
            throw new ToolCallException('That table isn’t built from an element query, so there is nothing to refresh.');
        }

        try {
            $refreshed = $plugin->querySource->refresh($model);
        } catch (Throwable $e) {
            throw new ToolCallException('Couldn’t refresh the table: ' . $e->getMessage());
        }

        if (!$refreshed) {
            throw new ToolCallException('Couldn’t refresh the table: ' . implode(' ', $model->getErrorSummary(true)));
        }

        return $this->detail($this->table((string)$model->id, $this->site($siteId, $user), false), $user);
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'legs_table_delete',
        description: 'Moves a table to the trash. Every embed and template that uses it stops rendering it. Its handle is freed, and restoring it from the trash in the control panel takes the handle back if nothing else has claimed it.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    #[RequiresPermission(Plugin::PERMISSION_DELETE)]
    public function deleteTable(
        #[Schema(minLength: 1, description: 'The table’s handle or ID.')]
        string $table,
    ): array {
        $user = $this->user(Plugin::PERMISSION_DELETE);
        $model = $this->table($table, $this->site(null, $user), false);
        $summary = ['id' => $model->id, 'handle' => $model->handle, 'title' => $model->title];

        try {
            $deleted = Plugin::getInstance()->tables->deleteTable($model);
        } catch (Throwable $e) {
            throw new ToolCallException('Couldn’t delete the table: ' . $e->getMessage());
        }

        if (!$deleted) {
            throw new ToolCallException('Couldn’t delete the table.');
        }

        return ['deleted' => true] + $summary;
    }

    // Helpers
    // -------------------------------------------------------------------------

    /**
     * The acting user, with Legs' view permission and optionally one more.
     */
    private function user(?string $permission = null): User
    {
        $user = $this->actor->user();

        if (!$user->can('accessCp') || !$user->can(Plugin::PERMISSION_VIEW) || ($permission !== null && !$user->can($permission))) {
            throw new ToolCallException('You don’t have permission to do that.');
        }

        return $user;
    }

    /**
     * The site to work in — the primary one unless asked — and one the user may edit content in,
     * as the table screen requires.
     */
    private function site(?int $siteId, User $user): Site
    {
        $sites = Craft::$app->getSites();
        $site = $siteId !== null ? $sites->getSiteById($siteId) : $sites->getPrimarySite();

        if (!$site) {
            throw new ToolCallException("There is no site with the ID $siteId.");
        }

        if (Craft::$app->getIsMultiSite() && !$user->can("editSite:$site->uid")) {
            throw new ToolCallException("You can’t edit content on the “{$site->getName()}” site.");
        }

        return $site;
    }

    /**
     * A table by handle or ID. Writes are aimed at the requested site even when the lookup had to
     * fall back to another one, so a save never lands on whichever site answered.
     */
    private function table(string $ref, Site $site, bool $forWrite): Table
    {
        $tables = Plugin::getInstance()->tables;
        $ref = trim($ref);
        $table = ctype_digit($ref)
            ? $tables->getTableById((int)$ref, $site->id)
            : $tables->getTableByHandle($ref, $site->id);

        if (!$table) {
            throw new ToolCallException("There is no table “{$ref}”. Call legs_tables_list to see the library.");
        }

        if ($forWrite) {
            $tables->pointAtSite($table, $site->id);
        }

        return $table;
    }

    /**
     * Lays the given grid keys over the table's current grid.
     *
     * @param array<string, mixed> $grid
     */
    private function applyGrid(Table $table, array $grid): void
    {
        $given = array_filter($grid, static fn($value) => $value !== null);

        if ($given === []) {
            return;
        }

        $table->setData(array_merge($table->getData()->toArray(), $given));
    }

    /**
     * Merges the given options into the table's, then turns off what this edition can't serve —
     * the same downgrade the table screen applies to a post.
     *
     * @param array<string, mixed>|null $options
     */
    private function applyOptions(Table $table, ?array $options): void
    {
        if ($options === null) {
            return;
        }

        $merged = RenderOptions::fromArray(array_merge($table->getOptions()->toArray(), $options));
        $table->setOptions(Edition::applyTo($merged, Plugin::getInstance()->isPro()));
    }

    /**
     * Makes the table query-built, under the same rules the table screen applies: Pro only, the
     * trust flag set from whether the actor is an admin, and a non-admin's config checked against
     * the policy before anything is saved.
     *
     * @param array<string, mixed> $config
     */
    private function applyQuery(Table $table, array $config, User $user): void
    {
        $plugin = Plugin::getInstance();

        if (!Edition::allowsQueryTables($plugin->isPro())) {
            throw new ToolCallException('Tables built from an element query are a Pro feature.');
        }

        $columns = [];

        foreach ($config['columns'] ?? [] as $column) {
            if (!is_array($column) || trim((string)($column['value'] ?? '')) === '') {
                continue;
            }

            $columns[] = [
                'label' => trim((string)($column['label'] ?? '')) ?: trim((string)$column['value']),
                'type' => QuerySource::columnType($column['type'] ?? null),
                'value' => trim((string)$column['value']),
            ];
        }

        if ($columns === []) {
            throw new ToolCallException('A query needs at least one column.');
        }

        $sourceConfig = [
            'elementType' => (string)($config['elementType'] ?? 'craft\\elements\\Entry'),
            'criteria' => is_array($config['criteria'] ?? null) ? $config['criteria'] : [],
            'columns' => $columns,
            'includeHeader' => (bool)($config['includeHeader'] ?? true),
            'trusted' => (bool)$user->admin,
        ];

        if (!$user->admin) {
            $errors = $plugin->querySource->policyErrors($sourceConfig);

            if ($errors !== []) {
                throw new ToolCallException(implode(' ', $errors));
            }
        }

        $table->source = Table::SOURCE_QUERY;
        $table->setSourceConfig($sourceConfig);
        $table->setData($plugin->querySource->build($sourceConfig, $table->siteId));
    }

    private function save(Table $table): void
    {
        try {
            $saved = Plugin::getInstance()->tables->saveTable($table);
        } catch (Throwable $e) {
            throw new ToolCallException('Couldn’t save the table: ' . $e->getMessage());
        }

        if (!$saved) {
            throw new ToolCallException('Couldn’t save the table: ' . implode(' ', $table->getErrorSummary(true)));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Table $table): array
    {
        $data = $table->getData();
        $site = Craft::$app->getSites()->getSiteById((int)$table->siteId);

        return [
            'id' => (int)$table->id,
            'uid' => $table->uid,
            'handle' => $table->handle,
            'title' => $table->title,
            'source' => $table->source,
            'translationMethod' => $table->translationMethod,
            'site' => $site?->handle,
            'siteId' => (int)$table->siteId,
            'rows' => $data->getRowCount(),
            'cols' => $data->getColCount(),
            'downloadable' => $table->getIsDownloadable(),
            'embedCode' => $table->getEmbedCode(),
            'cpEditUrl' => $table->getCpEditUrl(),
            'dateUpdated' => $table->dateUpdated?->format(DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Table $table, User $user): array
    {
        $handle = (string)$table->handle;
        $detail = $this->summary($table) + [
            'caption' => $table->caption,
            'description' => $table->description,
            'richText' => self::richText($handle),
            'twig' => sprintf("{{ craft.legs.render('%s') }}", $handle),
            'options' => $table->getOptions()->toArray(),
            'data' => $table->getData()->toArray(),
            'lastRefreshedAt' => $table->lastRefreshedAt?->format(DATE_ATOM),
            'downloadUrl' => (new \justinholtweb\legs\twig\LegsVariable())->exportUrl($handle),
        ];

        if ($table->source === Table::SOURCE_QUERY && $user->can(Plugin::PERMISSION_MANAGE)) {
            $config = $table->getSourceConfig() ?? [];
            $detail['query'] = [
                'elementType' => $config['elementType'] ?? null,
                'criteria' => $config['criteria'] ?? [],
                'columns' => $config['columns'] ?? [],
                'includeHeader' => (bool)($config['includeHeader'] ?? true),
                'trusted' => Plugin::getInstance()->querySource->isTrusted($config),
            ];
        }

        return $detail;
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function grid(Table $table, array $overrides): array
    {
        $options = $overrides
            ? RenderOptions::fromArray(array_merge($table->getOptions()->toArray(), $overrides))
            : $table->getOptions();
        $grid = Plugin::getInstance()->renderer->describe($table->getData(), $options);
        $grid['options'] = $grid['options']->toArray();

        return $grid;
    }

    /** The markup the CKEditor and Redactor table buttons insert. */
    public static function richText(string $handle): string
    {
        $encoded = htmlspecialchars($handle, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return sprintf('<div class="legs-embed" data-legs-handle="%s">{legs:%s:render}</div>', $encoded, $encoded);
    }
}
