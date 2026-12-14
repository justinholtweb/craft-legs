<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Elements;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Element\Actions\Delete;
use CraftCms\Cms\Element\Actions\Restore;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\User\Elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use DateTimeInterface;
use GraphQL\Type\Definition\Type;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use JustinHoltWeb\Legs\Elements\Queries\TableQuery;
use JustinHoltWeb\Legs\Elements\Validation\TableRules;
use JustinHoltWeb\Legs\Gql\Interfaces\TableInterface;
use JustinHoltWeb\Legs\Gql\Scope;
use JustinHoltWeb\Legs\Models\RenderOptions;
use JustinHoltWeb\Legs\Models\TableData;
use JustinHoltWeb\Legs\Plugin;
use JustinHoltWeb\Legs\Services\Renderer;
use JustinHoltWeb\Legs\Services\Tables;
use Override;
use Stringable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * A table in the library.
 *
 * Being a real element buys the index, search, permissions, relations, restore-from-trash — and,
 * the reason it is an element rather than a row in a settings screen, **reference tags**. Craft
 * parses ref tags over rich-text content and splices the result in as it comes back, so
 * `{legs:my-prices:render}` renders this table inside CKEditor content or any other field whose
 * output goes through `parseRefs()`, with no template changes and no per-editor rendering code.
 *
 * Localized: every table exists on every site (an embed on another site has to be able to find
 * it), and `translationMethod` decides whether the content is shared or per-site.
 *
 * @property TableRules $ruleset
 */
#[Ruleset(TableRules::class)] // @phpstan-ignore argument.type (Ruleset's template isn't covariant; core's own elements do this)
class Table extends Element
{
    public const string SOURCE_MANUAL = 'manual';

    public const string SOURCE_IMPORT = 'import';

    public const string SOURCE_QUERY = 'query';

    public const array SOURCES = [self::SOURCE_MANUAL, self::SOURCE_IMPORT, self::SOURCE_QUERY];

    /** One grid, copied to every site. */
    public const string TRANSLATION_NONE = 'none';

    /** A grid per site, edited independently. */
    public const string TRANSLATION_SITE = 'site';

    public const array TRANSLATION_METHODS = [self::TRANSLATION_NONE, self::TRANSLATION_SITE];

    /** The one GraphQL type tables have — see {@see TableInterface}. */
    public const string GQL_TYPE_NAME = 'LegsTable';

    /** Handles must start with a letter; dashes read better in a ref tag than camelCase does. */
    public const string HANDLE_PATTERN = '/^[a-zA-Z][a-zA-Z0-9_\-]*$/';

    public ?string $handle = null;

    public ?string $caption = null;

    public ?string $description = null;

    public string $source = self::SOURCE_MANUAL;

    public string $translationMethod = self::TRANSLATION_NONE;

    public int $rowCount = 0;

    public int $colCount = 0;

    public ?DateTimeInterface $lastRefreshedAt = null;

    private ?TableData $_data = null;

    private ?RenderOptions $_options = null;

    /** @var array<string, mixed>|null */
    private ?array $_sourceConfig = null;

    #[Override]
    public static function displayName(): string
    {
        return t('Table', category: 'legs');
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('table', category: 'legs');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Tables', category: 'legs');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('tables', category: 'legs');
    }

    #[Override]
    public static function refHandle(): ?string
    {
        return 'legs';
    }

    #[Override]
    public static function hasTitles(): bool
    {
        return true;
    }

    #[Override]
    public static function hasUris(): bool
    {
        return false;
    }

    #[Override]
    public static function hasStatuses(): bool
    {
        return false;
    }

    /**
     * Tables are localized — but every table exists on every site, whether or not its content is
     * translated. An embed on the Spanish page has to be able to *find* the table; whether the
     * words differ per site is a separate question, answered by {@see self::getIsTranslatable()}.
     */
    #[Override]
    public static function isLocalized(): bool
    {
        return true;
    }

    #[Override]
    public static function trackChanges(): bool
    {
        return true;
    }

    #[Override]
    public static function find(): TableQuery
    {
        return new TableQuery;
    }

    #[Override]
    public function getSupportedSites(): array
    {
        return Sites::getAllSiteIds()->all();
    }

    public function getIsTranslatable(): bool
    {
        return $this->translationMethod === self::TRANSLATION_SITE;
    }

    // Data
    // -------------------------------------------------------------------------

    /**
     * @param  TableData|array<string, mixed>|string|null  $value  Whatever the caller has — the element
     *                                                             query hands over raw JSON, the editor hands over a decoded array, and importers a model.
     */
    public function setData(mixed $value): void
    {
        $this->_data = match (true) {
            $value instanceof TableData => $value,
            is_array($value) => TableData::fromArray($value),
            is_string($value) => TableData::fromJson($value),
            default => null,
        };
    }

    public function getData(): TableData
    {
        return $this->_data ??= TableData::fromArray(null);
    }

    /**
     * @param  RenderOptions|array<string, mixed>|string|null  $value
     */
    public function setOptions(mixed $value): void
    {
        $this->_options = match (true) {
            $value instanceof RenderOptions => $value,
            is_array($value) => RenderOptions::fromArray($value),
            is_string($value) => RenderOptions::fromJson($value),
            default => null,
        };
    }

    public function getOptions(): RenderOptions
    {
        return $this->_options ??= Plugin::getInstance()->getSettings()->getDefaultRenderOptions();
    }

    /**
     * @param  array<string, mixed>|string|null  $value
     */
    public function setSourceConfig(mixed $value): void
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : null;
        }

        $this->_sourceConfig = is_array($value) ? $value : null;
    }

    /** @return array<string, mixed>|null */
    public function getSourceConfig(): ?array
    {
        return $this->_sourceConfig;
    }

    /**
     * The query hands `lastRefreshedAt` over as a string.
     */
    public function setLastRefreshedAt(mixed $value): void
    {
        $this->lastRefreshedAt = match (true) {
            $value instanceof DateTimeInterface => $value,
            is_string($value) && $value !== '' => Carbon::parse($value, 'UTC'),
            default => null,
        };
    }

    // Rendering
    // -------------------------------------------------------------------------

    /**
     * Renders the table.
     *
     * @param  array<string, mixed>  $options  Per-call overrides, for templates that want one table
     *                                         to behave differently. A plain ref tag cannot pass these, which is why the table's own options
     *                                         are the ones that matter; `{legs:x:render(compact)}` can (see {@see self::__get()}).
     */
    public function render(array $options = []): HtmlString
    {
        return app(Renderer::class)->render($this, $options);
    }

    /**
     * The property `{legs:my-prices:render}` resolves.
     *
     * Craft splices the result in as it is, so this is the entire rich-text integration: whatever
     * editor produced the content, the tag renders the same table the same way.
     */
    public function getRender(): HtmlString
    {
        return $this->render();
    }

    /**
     * Whether the front end may hand this table to a visitor as a file.
     *
     * Two conditions, both the author's: the table has to be enabled, and its `downloadable`
     * option has to be on. Nothing about the *request* can grant it.
     */
    public function getIsDownloadable(): bool
    {
        return $this->getOptions()->downloadable && $this->enabled && (bool) $this->getEnabledForSite();
    }

    /**
     * The tag an author copies out of the CP to embed this table.
     *
     * @param  array<string, mixed>  $overrides  Presentation options for this embed only.
     */
    public function getEmbedCode(array $overrides = []): string
    {
        $ref = $this->handle ?: (string) $this->id;

        if (! $overrides) {
            return sprintf('{legs:%s:render}', $ref);
        }

        return sprintf('{legs:%s:render(%s)}', $ref, RenderOptions::toEmbedOptions($overrides));
    }

    /**
     * Lets a reference tag carry presentation options: `{legs:prices:render(compact,perPage=10)}`.
     *
     * Craft resolves a reference tag by reading the named property off the element, and its
     * pattern is loose enough to allow parentheses — so an embed can say something about *this*
     * appearance without a second mechanism.
     *
     * `render` on its own is not handled here: the getter finds {@see self::getRender()} first.
     */
    #[Override]
    public function __get(string $name): mixed
    {
        $overrides = $this->parseRenderCall($name);

        return $overrides !== null ? $this->render($overrides) : parent::__get($name);
    }

    #[Override]
    public function __isset(string $name): bool
    {
        return $this->parseRenderCall($name) !== null || parent::__isset($name);
    }

    /**
     * @return array<string, mixed>|null The overrides, or null if this is not a render call.
     */
    private function parseRenderCall(string $name): ?array
    {
        if (! preg_match('/^render\((.*)\)$/s', $name, $matches)) {
            return null;
        }

        return RenderOptions::parseEmbedOptions($matches[1]);
    }

    // GraphQL
    // -------------------------------------------------------------------------

    #[Override]
    public static function baseGqlType(): Type
    {
        return TableInterface::getType();
    }

    /**
     * The schema components that grant this table: the whole library, or this table by UID.
     *
     * @param  Table|null  $context
     */
    #[Override]
    public static function gqlScopesByContext(mixed $context): array
    {
        $scopes = [Scope::COMPONENT.'.'.Scope::ALL];

        if ($context instanceof self && $context->uid) {
            $scopes[] = Scope::COMPONENT.'.'.$context->uid;
        }

        return $scopes;
    }

    #[Override]
    public function getGqlTypeName(): string
    {
        return self::GQL_TYPE_NAME;
    }

    // Element plumbing
    // -------------------------------------------------------------------------

    #[Override]
    public function getRef(): ?string
    {
        return $this->handle;
    }

    #[Override]
    public function getUiLabel(): string
    {
        return $this->title ?: t('Untitled table', category: 'legs');
    }

    #[Override]
    protected function cpEditUrl(): ?string
    {
        return $this->id ? "legs/tables/{$this->id}" : null;
    }

    #[Override]
    public function getPostEditUrl(): ?string
    {
        return cp_url('legs/tables');
    }

    #[Override]
    protected function crumbs(): array
    {
        return [
            new ActionItem()->label(t('Tables', category: 'legs'))->href(cp_url('legs/tables')),
        ];
    }

    /**
     * Fills in what a save can work out for itself before the rules look at it: a handle from the
     * title, and the denormalised size.
     */
    #[Override]
    public function prepareForValidation(): void
    {
        parent::prepareForValidation();

        if (! $this->handle && $this->title) {
            $this->handle = app(Tables::class)->uniqueHandle((string) $this->title, $this->id);
        }

        $data = $this->getData()->normalize();
        $this->rowCount = $data->getRowCount();
        $this->colCount = $data->getColCount();
    }

    /**
     * Frees the handle when a table goes to the trash.
     *
     * Craft's delete is a soft delete, so the row — and its handle — outlive the table an author
     * can see. Without this, deleting "prices" and immediately recreating it fails on a unique
     * index pointing at something invisible. The handle is parked under a suffix instead, and
     * {@see self::afterRestore()} claims it back.
     */
    #[Override]
    public function afterDelete(): void
    {
        if ($this->handle && $this->id) {
            DB::table('legs_tables')->where('id', $this->id)->update(['handle' => $this->parkedHandle()]);
        }

        parent::afterDelete();
    }

    /**
     * Takes the handle back out of the trash, or a variation of it if the name has been reused
     * meanwhile — a table that cannot come back is worse than one that comes back as `prices-2`.
     */
    #[Override]
    public function afterRestore(): void
    {
        if ($this->id) {
            $handle = preg_replace('/--trashed-\d+$/', '', (string) $this->handle) ?: 'table';
            $tables = app(Tables::class);

            if ($tables->handleIsTaken($handle, $this->id)) {
                $handle = $tables->uniqueHandle($handle, $this->id);
            }

            $this->handle = $handle;
            DB::table('legs_tables')->where('id', $this->id)->update(['handle' => $handle]);
        }

        parent::afterRestore();
    }

    private function parkedHandle(): string
    {
        return substr((string) $this->handle, 0, 200).'--trashed-'.$this->id;
    }

    #[Override]
    public function attributeLabels(): array
    {
        return array_merge(parent::attributeLabels(), [
            'handle' => t('Handle', category: 'legs'),
            'caption' => t('Caption', category: 'legs'),
        ]);
    }

    #[Override]
    public function beforeSave(bool $isNew): bool
    {
        if (! $this->handle && $this->title) {
            $this->handle = app(Tables::class)->uniqueHandle((string) $this->title, $this->id);
        }

        $data = $this->getData()->normalize();
        $this->rowCount = $data->getRowCount();
        $this->colCount = $data->getColCount();

        return parent::beforeSave($isNew);
    }

    /**
     * Writes the table's own rows. Runs inside the save transaction, once per site.
     */
    #[Override]
    public function afterSave(bool $isNew): void
    {
        if (! $this->propagating) {
            $this->saveGlobalRow();

            if ($this->getIsTranslatable()) {
                $this->saveContentRow((int) $this->siteId);
            } else {
                // One grid, copied everywhere — written from here rather than left to
                // propagation, because a propagated element carries the *target* site's content
                // (Craft loads the existing site element), so it has nothing to copy from.
                foreach ($this->getSupportedSites() as $siteId) {
                    $this->saveContentRow((int) (is_array($siteId) ? $siteId['siteId'] : $siteId));
                }
            }
        } elseif (! $this->contentRowExists((int) $this->siteId)) {
            // Craft is giving this table a presence on a site it did not have one on. A fresh
            // translation starts as a copy of whatever is on the element right now, which is
            // what an author expects to open and edit.
            $this->saveContentRow((int) $this->siteId);
        }

        parent::afterSave($isNew);
    }

    private function saveGlobalRow(): void
    {
        $now = now();

        $row = [
            'id' => $this->id,
            'handle' => $this->handle,
            'options' => $this->getOptions()->toJson(),
            'source' => $this->source,
            'sourceConfig' => $this->_sourceConfig ? json_encode($this->_sourceConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'translationMethod' => $this->translationMethod,
            'rowCount' => $this->rowCount,
            'colCount' => $this->colCount,
            'dateUpdated' => $now,
        ];

        DB::table('legs_tables')->upsert(
            [$row + ['dateCreated' => $now, 'uid' => $this->uid]],
            uniqueBy: ['id'],
            update: array_keys($row),
        );
    }

    private function saveContentRow(int $siteId): void
    {
        $now = now();

        $row = [
            'id' => $this->id,
            'siteId' => $siteId,
            'caption' => $this->caption,
            'description' => $this->description,
            'data' => $this->getData()->toJson(),
            'lastRefreshedAt' => $this->lastRefreshedAt ? Carbon::instance($this->lastRefreshedAt)->utc() : null,
            'dateUpdated' => $now,
        ];

        DB::table('legs_table_content')->upsert(
            [$row + ['dateCreated' => $now, 'uid' => (string) Str::uuid()]],
            uniqueBy: ['id', 'siteId'],
            update: array_keys($row),
        );
    }

    private function contentRowExists(int $siteId): bool
    {
        return DB::table('legs_table_content')->where('id', $this->id)->where('siteId', $siteId)->exists();
    }

    /**
     * Every cell, so a search for a value inside a table finds the table that holds it.
     */
    #[Override]
    protected function searchKeywords(string $attribute): string
    {
        if ($attribute === 'cells') {
            $words = [];

            foreach ($this->getData()->cells as $row) {
                foreach ($row as $cell) {
                    $words[] = strip_tags($cell);
                }
            }

            return implode(' ', $words);
        }

        return parent::searchKeywords($attribute);
    }

    #[Override]
    protected static function defineSearchableAttributes(): array
    {
        return ['title', 'handle', 'caption', 'description', 'cells'];
    }

    // Index
    // -------------------------------------------------------------------------

    #[Override]
    protected static function defineSources(string $context): array
    {
        return [
            [
                'key' => '*',
                'label' => t('All tables', category: 'legs'),
                'defaultSort' => ['title', 'asc'],
            ],
            ['heading' => t('Built from', category: 'legs')],
            [
                'key' => 'source:manual',
                'label' => t('Hand-edited', category: 'legs'),
                'criteria' => ['source' => self::SOURCE_MANUAL],
                'defaultSort' => ['title', 'asc'],
            ],
            [
                'key' => 'source:import',
                'label' => t('Imported', category: 'legs'),
                'criteria' => ['source' => self::SOURCE_IMPORT],
                'defaultSort' => ['title', 'asc'],
            ],
            [
                'key' => 'source:query',
                'label' => t('Element query', category: 'legs'),
                'criteria' => ['source' => self::SOURCE_QUERY],
                'defaultSort' => ['title', 'asc'],
            ],
        ];
    }

    #[Override]
    protected static function defineTableAttributes(): array
    {
        return [
            'handle' => ['label' => t('Handle', category: 'legs')],
            'size' => ['label' => t('Size', category: 'legs')],
            'embedCode' => ['label' => t('Embed', category: 'legs')],
            'source' => ['label' => t('Built from', category: 'legs')],
            'dateUpdated' => ['label' => t('Last Updated', category: 'app')],
            'dateCreated' => ['label' => t('Date Created', category: 'app')],
        ];
    }

    #[Override]
    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['handle', 'size', 'embedCode', 'dateUpdated'];
    }

    #[Override]
    protected static function defineSortOptions(): array
    {
        return [
            'title' => t('Title', category: 'app'),
            'handle' => t('Handle', category: 'legs'),
            'rowCount' => t('Rows', category: 'legs'),
            'dateUpdated' => t('Last Updated', category: 'app'),
            'dateCreated' => t('Date Created', category: 'app'),
        ];
    }

    #[Override]
    protected static function defineActions(string $source): array
    {
        return [
            Delete::class,
            Restore::class,
        ];
    }

    #[Override]
    protected function attributeHtml(string $attribute): string|Stringable
    {
        return match ($attribute) {
            'handle' => Html::tag('code', e((string) $this->handle)),
            // Read off the loaded grid rather than the denormalised counts, so a translated
            // table shows *this* site's shape rather than the one it was created with.
            'size' => e(t('{rows} × {cols}', [
                'rows' => $this->getData()->getRowCount(),
                'cols' => $this->getData()->getColCount(),
            ], category: 'legs')),
            'embedCode' => Html::tag('code', e($this->getEmbedCode()), ['class' => 'legs-embed-code']),
            'source' => e(match ($this->source) {
                self::SOURCE_QUERY => t('Element query', category: 'legs'),
                self::SOURCE_IMPORT => t('Imported', category: 'legs'),
                default => t('Hand-edited', category: 'legs'),
            }),
            default => parent::attributeHtml($attribute),
        };
    }

    // Permissions
    // -------------------------------------------------------------------------

    #[Override]
    public function canView(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_VIEW);
    }

    #[Override]
    public function canSave(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_MANAGE);
    }

    #[Override]
    public function canDuplicate(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_MANAGE);
    }

    #[Override]
    public function canDelete(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_DELETE);
    }

    #[Override]
    public function canCreateDrafts(User $user): bool
    {
        return false;
    }
}
