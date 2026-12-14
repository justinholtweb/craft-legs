<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Fields;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Contracts\McpOutputFieldInterface;
use CraftCms\Cms\Field\Contracts\PreviewableFieldInterface;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Mcp\McpOutputContext;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\ContentBlock;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Validation\Rule;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Gql\Interfaces\TableInterface;
use JustinHoltWeb\Legs\Gql\Scope;
use JustinHoltWeb\Legs\Gql\Types\InlineTableType;
use JustinHoltWeb\Legs\Gql\Types\Input\InlineTableInput;
use JustinHoltWeb\Legs\Mcp\Schemas;
use JustinHoltWeb\Legs\Models\InlineTable;
use JustinHoltWeb\Legs\Models\RenderOptions;
use JustinHoltWeb\Legs\Models\TableData;
use JustinHoltWeb\Legs\Plugin;
use JustinHoltWeb\Legs\Services\Renderer;
use JustinHoltWeb\Legs\Services\Tables;
use JustinHoltWeb\Legs\Ui\Controls\GridControl;
use Override;

use function CraftCms\Cms\t;

/**
 * The Legs field.
 *
 * One field type with a mode, rather than two field types, because the question an author is
 * really answering is "is this table shared or is it this entry's own?" — and the answer to that
 * should not change which field they have to go and add.
 *
 * Both modes hand templates something with `.render()`, `.data` and `.options`, so switching a
 * field between them does not rewrite anybody's templates.
 */
class TableField extends Field implements InputSchemaFieldInterface, McpOutputFieldInterface, PreviewableFieldInterface
{
    public const string MODE_INLINE = 'inline';

    public const string MODE_REFERENCE = 'reference';

    /** Which kind of table this field holds. */
    public string $mode = self::MODE_INLINE;

    /**
     * How many library tables a reference field may hold. 0 means no limit.
     *
     * One is not merely the default, it changes the value's shape: a field that holds one table
     * gives templates that table, so `entry.spec.render()` reads the way an author expects.
     * Anything else gives an {@see ElementCollection}.
     */
    public int $maxTables = 1;

    /** Whether authors may change presentation options per entry (inline mode). */
    public bool $showOptions = true;

    /** @var array<string, mixed> Render options handed to a new inline table. */
    public array $defaultOptions = [];

    /** Rows a new inline grid starts with. */
    public int $defaultRows = 3;

    /** Columns a new inline grid starts with. */
    public int $defaultCols = 3;

    #[Override]
    public static function displayName(): string
    {
        return t('Table', category: 'legs');
    }

    #[Override]
    public static function icon(): string
    {
        return 'table';
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('\\%s|\\%s|\\%s|null', InlineTable::class, Table::class, ElementCollection::class);
    }

    #[Override]
    public static function dbType(): string
    {
        return Query::TYPE_TEXT;
    }

    #[Override]
    public function getRules(): array
    {
        return [
            ...parent::getRules(),
            'mode' => ['required', Rule::in([self::MODE_INLINE, self::MODE_REFERENCE])],
            'defaultRows' => ['integer', 'min:1', 'max:50'],
            'defaultCols' => ['integer', 'min:1', 'max:50'],
            'maxTables' => ['integer', 'min:0'],
            'showOptions' => ['boolean'],
        ];
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        $options = RenderOptions::fromArray($this->defaultOptions ?: null);
        $inline = $this->mode !== self::MODE_REFERENCE;

        return Ui::make([
            UiField::make(t('What this field holds', category: 'legs'))
                ->instructions(t('An inline table belongs to the element it is on. A reference points at a table in Legs, so one edit updates every place it appears.', category: 'legs'))
                ->control(Choice::make('mode')->value($this->mode)->withoutPlaceholder()->reactive()->options([
                    ['label' => t('Its own table', category: 'legs'), 'value' => self::MODE_INLINE],
                    ['label' => t('A table from the library', category: 'legs'), 'value' => self::MODE_REFERENCE],
                ])),
            UiField::make(t('How many tables', category: 'legs'))
                ->instructions(t('One gives templates the table itself, so `entry.spec.render()` works. Anything else gives a collection to loop over. 0 means no limit.', category: 'legs'))
                ->control(Number::make('maxTables')->value($this->maxTables)->min(0)->size(3))
                ->visible(! $inline),
            UiField::make(t('Rows to start with', category: 'legs'))
                ->control(Number::make('defaultRows')->value($this->defaultRows)->min(1)->max(50)->size(3))
                ->visible($inline),
            UiField::make(t('Columns to start with', category: 'legs'))
                ->control(Number::make('defaultCols')->value($this->defaultCols)->min(1)->max(50)->size(3))
                ->visible($inline),
            UiField::make(t('Let authors change presentation options', category: 'legs'))
                ->instructions(t('Off, every table in this field uses the same options and authors only edit the grid.', category: 'legs'))
                ->control(Lightswitch::make('showOptions')->value($this->showOptions))
                ->visible($inline),
            UiField::make(t('Sortable by default', category: 'legs'))
                ->control(Lightswitch::make(['defaultOptions', 'sortable'])->value($options->sortable))
                ->visible($inline),
            UiField::make(t('When it is too wide', category: 'legs'))
                ->control(Choice::make(['defaultOptions', 'responsive'])->value($options->responsive)->withoutPlaceholder()->options(self::responsiveOptions(true)))
                ->visible($inline),
        ]);
    }

    // Values
    // -------------------------------------------------------------------------

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($this->mode === self::MODE_REFERENCE) {
            // Resolved in the element's own site, so an entry translated into Spanish points at
            // the Spanish version of the table it references.
            return $this->normalizeReference($value, $element?->siteId);
        }

        if ($value instanceof InlineTable) {
            return $value;
        }

        if (is_string($value)) {
            $value = trim($value) === '' ? null : json_decode($value, true);

            if (! is_array($value)) {
                return $this->newValue();
            }
        }

        if (is_array($value)) {
            // The editor, a GraphQL mutation or an agent's `elements_update` may send only some
            // options; the rest take this field's defaults rather than the plugin-wide ones.
            $value['options'] = array_merge(
                $this->newOptions()->toArray(),
                is_array($value['options'] ?? null) ? $value['options'] : [],
            );

            return InlineTable::fromArray($value);
        }

        return $this->newValue();
    }

    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($this->mode === self::MODE_REFERENCE) {
            if ($value instanceof Table) {
                return [$value->id];
            }

            if ($value instanceof ElementCollection) {
                return array_values($value->map(fn ($table) => $table->id)->all());
            }

            return [];
        }

        return $value instanceof InlineTable ? $value->toArray() : null;
    }

    #[Override]
    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        if ($value instanceof InlineTable) {
            return $value->isEmpty();
        }

        if ($value instanceof ElementCollection) {
            return $value->isEmpty();
        }

        return $value === null;
    }

    #[Override]
    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        if ($value instanceof InlineTable) {
            return $value->getSearchKeywords();
        }

        if ($value instanceof Table) {
            return (string) $value->title;
        }

        if ($value instanceof ElementCollection) {
            return $value->map(fn ($table) => (string) $table->title)->join(' ');
        }

        return '';
    }

    // Control panel
    // -------------------------------------------------------------------------

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        if ($this->mode === self::MODE_REFERENCE) {
            $tables = $this->resolveTables($context->value, $context->element?->siteId);

            return ElementSelect::make($context->path)
                ->mode($context->mode)
                ->elementType(Table::class)
                ->referenceElement($context->element)
                ->limit($this->maxTables ?: null)
                ->selectionLabel($this->holdsOne()
                    ? t('Choose a table', category: 'legs')
                    : t('Add a table', category: 'legs'))
                ->valueScope($this->uid ?? static::class)
                ->value(array_map(static fn (Table $table) => $table->id, $tables));
        }

        $inline = $context->value instanceof InlineTable
            ? $context->value
            : $this->normalizeValue($context->value, $context->element);

        if ($inline->data->isEmpty() && $inline->data->getRowCount() <= 1) {
            $inline = new InlineTable($this->starterGrid(), $inline->options, $inline->caption);
        }

        $isPro = Plugin::getInstance()->isPro();
        $nodes = [
            UiField::make(null, GridControl::make('data')->pro($isPro)),
        ];

        if ($this->showOptions) {
            $nodes[] = UiField::make(t('Caption', category: 'legs'), Text::make('caption'));
            $nodes[] = UiField::make(t('Sortable', category: 'legs'), Lightswitch::make(['options', 'sortable']));

            if ($isPro) {
                $nodes[] = UiField::make(t('Searchable', category: 'legs'), Lightswitch::make(['options', 'searchable']));
            }

            $nodes[] = UiField::make(t('When it is too wide', category: 'legs'), Choice::make(['options', 'responsive'])->withoutPlaceholder()->options(self::responsiveOptions($isPro)));
            $nodes[] = UiField::make(t('Striped rows', category: 'legs'), Lightswitch::make(['options', 'striped']));
            $nodes[] = UiField::make(t('Cell borders', category: 'legs'), Lightswitch::make(['options', 'bordered']));
            $nodes[] = UiField::make(t('Compact', category: 'legs'), Lightswitch::make(['options', 'compact']));
        }

        $value = $inline->toArray();
        $value['data'] = app(Renderer::class)->forEditing($inline->data)->toArray();

        return ContentBlock::make($context->path)
            ->mode($context->mode)
            ->clearable(false)
            ->viewMode('inline')
            ->ui(Ui::make($nodes))
            // Options an author can't see are still part of the value, so a save keeps them.
            ->value($value);
    }

    /**
     * What the element index shows: a size, not a wall of cell text.
     */
    #[Override]
    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        if ($value instanceof Table) {
            return e((string) $value->title);
        }

        if ($value instanceof ElementCollection && $value->isNotEmpty()) {
            return e($value->map(fn ($table) => (string) $table->title)->join(', '));
        }

        if ($value instanceof InlineTable && ! $value->isEmpty()) {
            return e(t('{rows} × {cols}', [
                'rows' => $value->data->getRowCount(),
                'cols' => $value->data->getColCount(),
            ], category: 'legs'));
        }

        return '';
    }

    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        return e(t('3 × 3', category: 'legs'));
    }

    // GraphQL
    // -------------------------------------------------------------------------

    /**
     * Inline tables are the element's own content, so they appear wherever the element does. A
     * reference field only appears in a schema that can read some table — it would otherwise be a
     * field that can only ever say null.
     */
    #[Override]
    public function includeInGqlSchema(GqlSchema $schema): bool
    {
        if ($this->mode !== self::MODE_REFERENCE) {
            return true;
        }

        return ! empty($schema->getAllScopePairsForAction('read')[Scope::COMPONENT]);
    }

    #[Override]
    public function getContentGqlType(): Type|array
    {
        if ($this->mode !== self::MODE_REFERENCE) {
            return [
                'name' => $this->handle,
                'type' => InlineTableType::getType(),
                'resolve' => self::class.'::resolveInlineGql',
            ];
        }

        return [
            'name' => $this->handle,
            'type' => $this->holdsOne()
                ? TableInterface::getType()
                : Type::nonNull(Type::listOf(Type::nonNull(TableInterface::getType()))),
            'resolve' => self::class.'::resolveReferenceGql',
        ];
    }

    /**
     * What a mutation may set this field to. Inline mode takes the field's own serialized shape
     * ({@see InlineTableInput}); reference mode takes table IDs, like any relation field.
     */
    #[Override]
    public function getContentGqlMutationArgumentType(): Type|array
    {
        if ($this->mode === self::MODE_REFERENCE) {
            return [
                'name' => $this->handle,
                'type' => Type::listOf(Type::int()),
                'description' => $this->holdsOne()
                    ? 'The ID of a Legs library table, in a list.'
                    : 'IDs of Legs library tables, in order.',
            ];
        }

        return [
            'name' => $this->handle,
            'type' => InlineTableInput::getType(),
            'description' => 'This element’s own table: {data: {cells, headerRows, footerRows}, options, caption}. The whole value is replaced.',
        ];
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $arguments
     */
    public static function resolveInlineGql(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): ?InlineTable
    {
        $value = $source instanceof ElementInterface ? $source->getFieldValue($resolveInfo->fieldName) : null;

        return $value instanceof InlineTable ? $value : null;
    }

    /**
     * A reference field hands out only the tables the schema has been given, and only live ones
     * — the same rule as the root queries, applied here because a field value is resolved by the
     * field rather than by an element query GraphQL could narrow.
     *
     * @internal
     *
     * @param  array<string, mixed>  $arguments
     * @return Table|list<Table>|null
     */
    public static function resolveReferenceGql(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        $value = $source instanceof ElementInterface ? $source->getFieldValue($resolveInfo->fieldName) : null;

        if ($value instanceof ElementCollection) {
            return array_values(array_filter(
                $value->all(),
                static fn ($table) => $table instanceof Table && Scope::canRead($table),
            ));
        }

        return $value instanceof Table && Scope::canRead($value) ? $value : null;
    }

    // MCP
    // -------------------------------------------------------------------------

    /**
     * What an agent may set this field to through `elements_create` / `elements_update`: the
     * inline value's stored shape, or a list of table IDs. Shared with Legs' own MCP tools.
     *
     * @return array<string, mixed>
     */
    public function getInputSchema(): array
    {
        if ($this->mode === self::MODE_REFERENCE) {
            $schema = [
                'type' => 'array',
                'items' => ['type' => 'integer', 'minimum' => 1],
                'description' => 'Legs library table IDs, in order (legs_tables_list lists them). IDs that aren’t tables are dropped.',
            ];

            if ($this->maxTables > 0) {
                $schema['maxItems'] = $this->maxTables;
            }

            return $schema;
        }

        return [
            'type' => 'object',
            'description' => 'This element’s own table. The whole value is replaced: data is the grid, options and caption its presentation; options left out take the field’s defaults.',
            'properties' => [
                'data' => [
                    'type' => 'object',
                    'properties' => [
                        'cells' => Schemas::CELLS,
                        'headerRows' => ['type' => 'integer', 'minimum' => 0, 'description' => 'How many leading rows are header rows. Default 1.'],
                        'footerRows' => ['type' => 'integer', 'minimum' => 0, 'description' => 'How many trailing rows are footer rows. Default 0.'],
                        'columns' => Schemas::COLUMNS,
                        'rows' => Schemas::ROWS,
                        'merges' => Schemas::MERGES,
                    ],
                    'required' => ['cells'],
                    'additionalProperties' => false,
                ],
                'options' => Schemas::OPTIONS,
                'caption' => ['type' => ['string', 'null'], 'description' => 'The table’s <caption>.'],
            ],
            'required' => ['data'],
            'additionalProperties' => false,
        ];
    }

    /**
     * What an agent reads: the inline value in the shape it is written, or the referenced tables
     * as elements — which core then summarises and filters by what the agent's user may see.
     */
    public function getMcpValue(mixed $value, ElementInterface $element, McpOutputContext $context): mixed
    {
        if ($value instanceof InlineTable) {
            return $value->toArray();
        }

        if ($value instanceof Table) {
            return [$value];
        }

        if ($value instanceof ElementCollection) {
            return array_values($value->all());
        }

        return null;
    }

    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @return Table|ElementCollection<int, Table>|null
     */
    private function normalizeReference(mixed $value, ?int $siteId = null): mixed
    {
        $tables = $this->resolveTables($value, $siteId);

        if ($this->holdsOne()) {
            return $tables[0] ?? null;
        }

        return ElementCollection::make($tables);
    }

    /**
     * @return list<Table> The referenced tables, in the order they were chosen, with anything
     *                     that no longer exists quietly dropped — a deleted table should cost you that table, not
     *                     the page.
     */
    private function resolveTables(mixed $value, ?int $siteId = null): array
    {
        if ($value instanceof Table) {
            return [$value];
        }

        if ($value instanceof ElementCollection) {
            /** @var list<Table> $tables */
            $tables = array_values($value->all());

            return $tables;
        }

        if (is_string($value) && str_starts_with(trim($value), '[')) {
            $value = json_decode($value, true);
        }

        // An element select posts its IDs, sometimes under `ids`.
        if (is_array($value) && array_key_exists('ids', $value)) {
            $value = $value['ids'];
        }

        $refs = is_array($value) ? $value : [$value];
        $tables = [];
        $service = app(Tables::class);

        foreach ($refs as $ref) {
            if ($ref instanceof Table) {
                $tables[] = $ref;

                continue;
            }

            if ($ref === null || $ref === '' || $ref === false || is_array($ref)) {
                continue;
            }

            $table = is_numeric($ref)
                ? $service->getTableById((int) $ref, $siteId)
                : $service->getTableByHandle((string) $ref, $siteId);

            if ($table) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    private function holdsOne(): bool
    {
        return $this->maxTables === 1;
    }

    private function newOptions(): RenderOptions
    {
        return $this->defaultOptions
            ? RenderOptions::fromArray($this->defaultOptions)
            : Plugin::getInstance()->getSettings()->getDefaultRenderOptions();
    }

    private function newValue(): InlineTable
    {
        return new InlineTable(TableData::fromArray(null), $this->newOptions());
    }

    private function starterGrid(): TableData
    {
        $rows = [];

        for ($r = 0; $r < max(1, $this->defaultRows); $r++) {
            $rows[] = array_fill(0, max(1, $this->defaultCols), '');
        }

        return TableData::fromRows($rows, 1);
    }

    /**
     * @return list<array{label: string, value: string, disabled?: bool}>
     */
    private static function responsiveOptions(bool $isPro): array
    {
        return [
            ['label' => t('Scroll sideways', category: 'legs'), 'value' => RenderOptions::RESPONSIVE_SCROLL],
            ['label' => t('Stack each row', category: 'legs').($isPro ? '' : ' (Pro)'), 'value' => RenderOptions::RESPONSIVE_STACK, 'disabled' => ! $isPro],
            ['label' => t('Nothing', category: 'legs'), 'value' => RenderOptions::RESPONSIVE_NONE],
        ];
    }
}
