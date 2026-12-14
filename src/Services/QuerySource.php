<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Services;

use BadMethodCallException;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Events\ElementDeleted;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Jobs\RefreshTable;
use JustinHoltWeb\Legs\Models\TableData;
use JustinHoltWeb\Legs\Plugin;
use Stringable;
use Throwable;

use function CraftCms\Cms\renderObjectTemplate;
use function CraftCms\Cms\renderSandboxedObjectTemplate;
use function CraftCms\Cms\t;

/**
 * Tables built from an element query — the thing TablePress cannot do, because WordPress has no
 * equivalent of one.
 *
 * The grid is *materialised*, not resolved at render: a table on a busy page must not run an
 * element query per request, and a query table must render identically to a hand-typed one
 * (same cache behaviour, same export, same embed). Freshness is kept by rebuilding on a
 * debounce when a matching element is saved, which is cheap and — unlike a render-time query —
 * happens once per edit rather than once per visitor.
 */
class QuerySource
{
    public const string TYPE_ATTRIBUTE = 'attribute';

    public const string TYPE_FIELD = 'field';

    public const string TYPE_TEMPLATE = 'template';

    public const string DEFAULT_ELEMENT_TYPE = Entry::class;

    /** How long a save waits for its neighbours before a rebuild is queued. */
    private const int DEBOUNCE_SECONDS = 30;

    /**
     * What a query table saved by someone who is not an admin may list.
     *
     * Content, and nothing else. A query runs in the queue with no user, so it can read anything —
     * and the result can be published and offered as a download. Until 5.1.1 the "manage tables"
     * permission was enough to list users' email addresses and password hashes, or to run a
     * template column reading the database password, and hand either to anonymous visitors.
     * Admins can still query anything.
     */
    public const array CONTENT_ELEMENT_TYPES = [
        Entry::class,
        Asset::class,
        'CraftCms\\Commerce\\Elements\\Product',
        'CraftCms\\Commerce\\Elements\\Variant',
    ];

    /**
     * Craft 5's element classes, as stored in a Legs 5 query table's config, and what they are now.
     * Categories and tags are gone from Craft 6 core (Craft converts them to entries), so a query
     * for them has nothing to list until its config is pointed at a section.
     */
    public const array LEGACY_ELEMENT_TYPES = [
        'craft\\elements\\Entry' => Entry::class,
        'craft\\elements\\Asset' => Asset::class,
        'craft\\elements\\User' => 'CraftCms\\Cms\\User\\Elements\\User',
        'craft\\elements\\Address' => 'CraftCms\\Cms\\Address\\Elements\\Address',
        'craft\\commerce\\elements\\Product' => 'CraftCms\\Commerce\\Elements\\Product',
        'craft\\commerce\\elements\\Variant' => 'CraftCms\\Commerce\\Elements\\Variant',
    ];

    /** Attributes no non-admin query reads, on any element type. */
    private const array DENIED_ATTRIBUTES = [
        'password', 'newpassword', 'currentpassword', 'verificationcode', 'authkey', 'unverifiedemail',
        'lastloginattemptip', 'email', 'ipaddress', 'useragent',
    ];

    /**
     * An element type as Craft 6 names it, whatever a stored or posted config says.
     */
    public static function elementType(mixed $type): string
    {
        $type = is_string($type) && $type !== '' ? ltrim($type, '\\') : self::DEFAULT_ELEMENT_TYPE;

        return self::LEGACY_ELEMENT_TYPES[$type] ?? $type;
    }

    /**
     * Whether a stored config was saved by an admin. Configs saved before 5.1.1 carry no flag and
     * are treated as untrusted until an admin re-saves them.
     *
     * @param  array<string, mixed>  $config
     */
    public function isTrusted(array $config): bool
    {
        return ($config['trusted'] ?? false) === true;
    }

    /**
     * Why a non-admin may not save this config, as messages — empty when they may.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public function policyErrors(array $config): array
    {
        $errors = [];
        $elementType = self::elementType($config['elementType'] ?? null);

        if (! in_array($elementType, self::CONTENT_ELEMENT_TYPES, true)) {
            $errors[] = t('Only an admin can build a table from that element type.', category: 'legs');
        }

        foreach ($config['columns'] ?? [] as $column) {
            $type = $column['type'] ?? self::TYPE_ATTRIBUTE;
            $value = (string) ($column['value'] ?? '');

            if ($type === self::TYPE_TEMPLATE) {
                $errors[] = t('Only an admin can add a template column.', category: 'legs');
            } elseif ($type === self::TYPE_ATTRIBUTE && $this->attributeIsDenied($value)) {
                $errors[] = t('“{attribute}” can’t be listed in a table.', ['attribute' => $value], category: 'legs');
            }
        }

        if (array_key_exists('status', is_array($config['criteria'] ?? null) ? $config['criteria'] : [])) {
            $errors[] = t('Only an admin can list disabled or expired content.', category: 'legs');
        }

        return array_values(array_unique($errors));
    }

    private function attributeIsDenied(string $attribute): bool
    {
        return in_array(strtolower(trim($attribute)), self::DENIED_ATTRIBUTES, true);
    }

    /**
     * Rebuilds a query table whenever an element that could be in it is saved or deleted.
     */
    public function register(): void
    {
        Event::listen(ElementSaved::class, function (ElementSaved $event): void {
            $this->onElementChanged($event->element);
        });

        Event::listen(ElementDeleted::class, function (ElementDeleted $event): void {
            $this->onElementChanged($event->element);
        });
    }

    /**
     * Rebuilds a table from its query and saves it.
     *
     * @throws Throwable
     */
    public function refresh(Table $table): bool
    {
        if ($table->source !== Table::SOURCE_QUERY) {
            return false;
        }

        $config = $table->getSourceConfig() ?? [];
        $tables = app(Tables::class);

        // A translated query table is a different query per site — the entries in a Spanish
        // section are not the entries in an English one — so each site is built and saved on its
        // own. A shared one is built once from the site it is being refreshed in and copied
        // everywhere by the save itself.
        if (! $table->getIsTranslatable()) {
            $table->setData($this->build($config, $table->siteId));
            $table->lastRefreshedAt = Carbon::now();

            return $tables->saveTable($table, false);
        }

        $saved = true;

        foreach (Sites::getAllSiteIds()->all() as $siteId) {
            $siteTable = $tables->getTableById((int) $table->id, (int) $siteId);

            if (! $siteTable) {
                continue;
            }

            $tables->pointAtSite($siteTable, (int) $siteId);
            $siteTable->setData($this->build($config, (int) $siteId));
            $siteTable->lastRefreshedAt = Carbon::now();
            $saved = $tables->saveTable($siteTable, false) && $saved;
        }

        return $saved;
    }

    /**
     * Runs the configured query and lays the results out as a grid.
     *
     * @param  array<string, mixed>  $config
     */
    public function build(array $config, ?int $siteId = null): TableData
    {
        $elementType = self::elementType($config['elementType'] ?? null);

        if (! is_subclass_of($elementType, ElementInterface::class)) {
            return TableData::fromArray(null);
        }

        // Enforced here as well as on save, so a table saved before the rule existed — or by
        // somebody who is no longer an admin — cannot keep publishing what it should not.
        $trusted = $this->isTrusted($config);

        if (! $trusted && ! in_array($elementType, self::CONTENT_ELEMENT_TYPES, true)) {
            return TableData::fromArray(null);
        }

        if (! $trusted && is_array($config['criteria'] ?? null)) {
            unset($config['criteria']['status']);
        }

        $columns = array_values(array_filter($config['columns'] ?? [], static fn ($column) => is_array($column) && ($column['value'] ?? '') !== ''));

        if (! $columns) {
            return TableData::fromArray(null);
        }

        $query = Elements::createElementQuery($elementType);

        foreach ($this->criteria($config) as $param => $value) {
            try {
                $query->$param($value);
            } catch (BadMethodCallException) {
                // Not a param this element type has: a section criterion on assets, say.
            }
        }

        // Set last, so a stored `siteId` in the criteria cannot quietly make every site's copy
        // of a translated table show the same site's content.
        if ($siteId !== null) {
            $query->siteId($siteId);
        }

        $rows = [];
        $includeHeader = (bool) ($config['includeHeader'] ?? true);

        if ($includeHeader) {
            $rows[] = array_map(static fn (array $column) => (string) ($column['label'] ?? $column['value']), $columns);
        }

        foreach ($query->all() as $element) {
            $row = [];

            foreach ($columns as $column) {
                $row[] = $this->columnValue($element, $column, $trusted);
            }

            $rows[] = $row;
        }

        return TableData::fromRows($rows, $includeHeader ? 1 : 0);
    }

    /**
     * Only criteria a table has any business setting.
     *
     * An allow-list rather than a pass-through: every key becomes a method call on the query, and
     * a stored config is not a place to accept arbitrary ones.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function criteria(array $config): array
    {
        $criteria = is_array($config['criteria'] ?? null) ? $config['criteria'] : [];
        $allowed = [
            'section', 'sectionId', 'type', 'typeId', 'group', 'groupId', 'volume', 'volumeId',
            'kind', 'authorId', 'status', 'search', 'relatedTo', 'level', 'descendantOf',
            'ancestorOf', 'orderBy', 'limit', 'offset', 'site', 'siteId', 'slug', 'id',
            'postDate', 'expiryDate', 'title', 'uri', 'hasDescendants', 'editable',
        ];

        $criteria = array_intersect_key($criteria, array_flip($allowed));

        // A query table with no limit is a table that can grow to 40,000 rows without anyone
        // deciding it should.
        $criteria['limit'] = min(5000, max(1, (int) ($criteria['limit'] ?? 500)));

        return $criteria;
    }

    /**
     * @param  array<string, mixed>  $column
     */
    private function columnValue(ElementInterface $element, array $column, bool $trusted = true): string
    {
        $value = (string) ($column['value'] ?? '');
        $type = $column['type'] ?? self::TYPE_ATTRIBUTE;

        if (! $trusted && $type === self::TYPE_ATTRIBUTE && $this->attributeIsDenied($value)) {
            return '';
        }

        try {
            return match ($type) {
                // Craft's object templates call the subject `object`; `element` is passed as
                // well because that is what anyone writing one of these will type first.
                self::TYPE_TEMPLATE => $this->renderTemplateColumn($value, $element, $trusted),
                self::TYPE_FIELD => $this->stringify($element->getFieldValue($value)),
                default => $this->stringify($element->$value ?? ''),
            };
        } catch (Throwable $e) {
            Log::warning(sprintf('Legs could not read “%s” from element %s: %s', $value, $element->id, $e->getMessage()));

            return '';
        }
    }

    /**
     * An admin's template column runs as written. Anyone else's runs inside Craft's Twig sandbox.
     */
    private function renderTemplateColumn(string $template, ElementInterface $element, bool $trusted): string
    {
        $variables = ['element' => $element];

        return $trusted
            ? renderObjectTemplate($template, $element, $variables)
            : renderSandboxedObjectTemplate($template, $element, $variables);
    }

    private function stringify(mixed $value): string
    {
        if ($value === null || $value === false) {
            return '';
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->isoFormat('ll');
        }

        if ($value instanceof ElementInterface) {
            return $value->getUiLabel();
        }

        if (is_iterable($value)) {
            $parts = [];

            foreach ($value as $item) {
                $parts[] = $item instanceof ElementInterface ? $item->getUiLabel() : (is_scalar($item) ? (string) $item : '');
            }

            return implode(', ', array_filter($parts));
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Queues a rebuild of every query table that could contain this element.
     *
     * Deliberately coarse: matching on element type alone rather than trying to work out whether
     * *this* element would have matched *that* criteria. Getting that wrong in the strict
     * direction means a table that quietly stops updating, which is far worse than an occasional
     * unnecessary rebuild of a 500-row query.
     */
    private function onElementChanged(ElementInterface $element): void
    {
        $plugin = Plugin::getInstance();

        if (! $plugin->isPro() || ! $plugin->getSettings()->refreshOnElementSave) {
            return;
        }

        if ($element instanceof Table || ElementHelper::isDraftOrRevision($element)) {
            return;
        }

        /** @var list<Table> $tables */
        $tables = Table::find()->source(Table::SOURCE_QUERY)->status(null)->all();

        foreach ($tables as $table) {
            $elementType = self::elementType(($table->getSourceConfig() ?? [])['elementType'] ?? null);

            if (! $element instanceof $elementType) {
                continue;
            }

            $this->scheduleRefresh($table);
        }
    }

    /**
     * One rebuild per burst of edits: a resave of 400 entries must not queue 400 jobs.
     */
    private function scheduleRefresh(Table $table): void
    {
        if (! Cache::add("legs:refresh:{$table->id}", true, self::DEBOUNCE_SECONDS * 2)) {
            return;
        }

        RefreshTable::dispatch((int) $table->id)->delay(now()->addSeconds(self::DEBOUNCE_SECONDS));
    }
}
