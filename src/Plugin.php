<?php

namespace justinholtweb\legs;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlSchemaComponentsEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\FileHelper;
use craft\helpers\Html;
use craft\services\Elements;
use craft\services\Fields;
use craft\services\Gql;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use HTMLPurifier_Config;
use justinholtweb\legs\elements\Table;
use justinholtweb\legs\fields\TableField;
use justinholtweb\legs\gql\interfaces\TableInterface;
use justinholtweb\legs\gql\Scope;
use justinholtweb\legs\gql\TableQueries;
use justinholtweb\legs\models\Settings;
use justinholtweb\legs\services\Exporter;
use justinholtweb\legs\services\Formulas;
use justinholtweb\legs\services\Importer;
use justinholtweb\legs\services\QuerySource;
use justinholtweb\legs\services\Renderer;
use justinholtweb\legs\services\Tables;
use justinholtweb\legs\twig\Extension;
use justinholtweb\legs\twig\LegsVariable;
use Throwable;
use yii\base\Event;

/**
 * Legs — build a table once, use it anywhere.
 *
 * @property-read Tables $tables
 * @property-read Renderer $renderer
 * @property-read Formulas $formulas
 * @property-read Importer $importer
 * @property-read Exporter $exporter
 * @property-read QuerySource $querySource
 * @property-read Settings $settings
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const EDITION_LITE = 'lite';
    public const EDITION_PRO = 'pro';

    public const PERMISSION_VIEW = 'legs:viewTables';
    public const PERMISSION_MANAGE = 'legs:manageTables';
    public const PERMISSION_DELETE = 'legs:deleteTables';

    /** Log category used by everything in the plugin. */
    public const LOG_CATEGORY = 'legs';

    /** The first Craft release whose MCP server Legs registers its tools with. */
    public const MCP_MIN_CRAFT_VERSION = '5.12.1';

    public string $schemaVersion = '1.1.0';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    public static function editions(): array
    {
        return [
            self::EDITION_LITE,
            self::EDITION_PRO,
        ];
    }

    public static function config(): array
    {
        return [
            'components' => [
                'tables' => Tables::class,
                'renderer' => Renderer::class,
                'formulas' => Formulas::class,
                'importer' => Importer::class,
                'exporter' => Exporter::class,
                'querySource' => QuerySource::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        $this->registerElementTypes();
        $this->registerFieldTypes();
        $this->registerCpRoutes();
        $this->registerSiteRoutes();
        $this->registerPermissions();
        $this->registerGraphQl();
        $this->registerTwig();
        $this->registerRichTextIntegrations();
        $this->registerMcp();
        $this->querySource->register();
    }

    /** Whether the Pro feature set is available. Every edition check goes through here. */
    public function isPro(): bool
    {
        return $this->is(self::EDITION_PRO, '>=');
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        $item['label'] = Craft::t('legs', 'Legs');

        $item['subnav'] = [
            'tables' => [
                'label' => Craft::t('legs', 'Tables'),
                'url' => 'legs/tables',
            ],
        ];

        if (Craft::$app->getUser()->getIsAdmin()) {
            $item['subnav']['settings'] = [
                'label' => Craft::t('legs', 'Settings'),
                'url' => 'settings/plugins/legs',
            ];
        }

        return $this->customiseNavItem($item, $this->getSettings());
    }

    /**
     * The sidebar label and icon from settings: label, then pasted SVG (sanitized every time it's
     * drawn), then an icon name, then Legs' own icon. Craft's Settings → Control Panel Navigation
     * overrides still win, because Craft applies them afterwards. A bad value never breaks the nav.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public function customiseNavItem(array $item, Settings $settings): array
    {
        $label = trim((string)$settings->navLabel);

        if ($label !== '') {
            $item['label'] = $label;
        }

        $svg = trim((string)$settings->navIconSvg);
        $icon = trim((string)$settings->navIcon);

        try {
            if ($svg !== '' && Settings::isSvgMarkup($svg)) {
                $sanitized = Html::svg($svg, true, true, true);

                if ($sanitized !== '') {
                    $item['icon'] = $sanitized;

                    return $item;
                }
            }

            if ($icon !== '' && Settings::iconExists($icon)) {
                $item['icon'] = $icon;
            }
        } catch (Throwable $e) {
            Craft::warning("Couldn’t draw the custom nav icon: {$e->getMessage()}", self::LOG_CATEGORY);
        }

        return $item;
    }

    /**
     * Whether Craft's MCP server is here to register with: Craft 5.12.1 or later, where the
     * server, its attributes and `McpOutputContext` all exist. Legs still installs on 5.3+.
     */
    public static function mcpAvailable(?string $craftVersion = null): bool
    {
        return version_compare($craftVersion ?? Craft::$app->getVersion(), self::MCP_MIN_CRAFT_VERSION, '>=')
            && class_exists(\craft\services\Mcp::class)
            && class_exists(\Mcp\Capability\Attribute\McpTool::class);
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('legs/settings', [
            'settings' => $this->getSettings(),
            'plugin' => $this,
            'purifierConfigs' => $this->purifierConfigOptions(),
        ]);
    }

    /**
     * The HTML Purifier config cell content is cleaned with.
     *
     * Table cells are a rich-text surface like any other — an author can put a link or a
     * `<strong>` in one — so they get the same treatment Craft's own rich-text fields get,
     * including the site's own `config/htmlpurifier/` file if it has named one.
     */
    public function purifierConfig(): HTMLPurifier_Config
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->autoFinalize = false;

        $options = [
            'Attr.AllowedFrameTargets' => ['_blank'],
            'Attr.EnableID' => true,
            'HTML.SafeIframe' => true,
        ];

        $file = $this->getSettings()->purifierConfig;

        if ($file) {
            $path = Craft::$app->getPath()->getConfigPath() . DIRECTORY_SEPARATOR . 'htmlpurifier' . DIRECTORY_SEPARATOR . $file . '.json';

            if (is_file($path)) {
                $decoded = json_decode(file_get_contents($path), true);

                if (is_array($decoded)) {
                    $options = $decoded;
                }
            }
        }

        foreach ($options as $option => $value) {
            $config->set($option, $value);
        }

        return $config;
    }

    /** @return array<string, string> */
    public function purifierConfigOptions(): array
    {
        $options = ['' => Craft::t('legs', 'Default')];
        $path = Craft::$app->getPath()->getConfigPath() . DIRECTORY_SEPARATOR . 'htmlpurifier';

        if (is_dir($path)) {
            foreach (FileHelper::findFiles($path, ['only' => ['*.json'], 'recursive' => false]) as $file) {
                $name = pathinfo($file, PATHINFO_FILENAME);
                $options[$name] = $name;
            }
        }

        return $options;
    }

    private function registerElementTypes(): void
    {
        Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = Table::class;
        });
    }

    private function registerFieldTypes(): void
    {
        Event::on(Fields::class, Fields::EVENT_REGISTER_FIELD_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = TableField::class;
        });
    }

    private function registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules += [
                'legs' => 'legs/tables/index',
                'legs/tables' => 'legs/tables/index',
                'legs/tables/new' => 'legs/tables/edit',
                'legs/tables/<tableId:\d+>' => 'legs/tables/edit',
            ];
        });
    }

    /**
     * The front-end download route, `legs/export/<handle>/<format>` unless the site moved it.
     *
     * Registered for everyone, because the gate is the table's own `downloadable` option rather
     * than the existence of the route — a site with no downloadable tables has a route that
     * 404s, which is what it would have anyway. A blank `exportPath` setting registers nothing.
     */
    private function registerSiteRoutes(): void
    {
        $path = $this->getSettings()->normalizedExportPath();

        if ($path === null) {
            return;
        }

        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event) use ($path) {
            $event->rules += [
                "$path/<handle:[\w\-]+>" => 'legs/export/download',
                "$path/<handle:[\w\-]+>/<format:(csv|json|html|xlsx)>" => 'legs/export/download',
            ];
        });
    }

    private function registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $event->permissions[] = [
                'heading' => Craft::t('legs', 'Legs'),
                'permissions' => [
                    self::PERMISSION_VIEW => [
                        'label' => Craft::t('legs', 'View tables'),
                        'nested' => [
                            self::PERMISSION_MANAGE => [
                                'label' => Craft::t('legs', 'Create and edit tables'),
                            ],
                            self::PERMISSION_DELETE => [
                                'label' => Craft::t('legs', 'Delete tables'),
                            ],
                        ],
                    ],
                ],
            ];
        });
    }

    /**
     * `legsTables` / `legsTable` / `legsTableCount`, the `LegsTable` type, and the schema
     * components that grant them: the whole library, or one table at a time.
     *
     * Not an edition feature — a headless site needs to read its tables as much as a Twig one.
     */
    private function registerGraphQl(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_TYPES, function(RegisterGqlTypesEvent $event) {
            $event->types[] = TableInterface::class;
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, function(RegisterGqlQueriesEvent $event) {
            $event->queries = array_merge($event->queries, TableQueries::getQueries());
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS, function(RegisterGqlSchemaComponentsEvent $event) {
            $components = [
                Scope::COMPONENT . '.' . Scope::ALL . ':read' => [
                    'label' => Craft::t('legs', 'Query for all tables, including ones created later'),
                ],
            ];

            $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

            foreach ($this->tables->getAllTables($primarySiteId) as $table) {
                $components[Scope::COMPONENT . '.' . $table->uid . ':read'] = [
                    'label' => Craft::t('legs', 'Query for the “{name}” table', ['name' => $table->getUiLabel()]),
                ];
            }

            $event->queries[Craft::t('legs', 'Legs tables')] = $components;
        });
    }

    /**
     * Legs' tools on Craft's MCP server (`php craft mcp/serve`, or HTTP), and a line in the
     * instructions every client gets on connect saying how a table gets into rich text. Legs
     * fields take part in core's `elements_*` tools through their GraphQL input type, which core
     * turns into the field's JSON schema; their output is the field's own serialized value.
     */
    private function registerMcp(): void
    {
        if (!self::mcpAvailable()) {
            return;
        }

        Event::on(
            \craft\services\Mcp::class,
            \craft\services\Mcp::EVENT_REGISTER_CAPABILITY_TYPES,
            static function(RegisterComponentTypesEvent $event) {
                $event->types[] = mcp\LegsTools::class;
            },
        );

        Event::on(
            \craft\mcp\AdminInstructions::class,
            \craft\mcp\AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS,
            static function(\craft\mcp\events\CollectingServerInstructions $event) {
                $event->instructions[] = mcp\LegsTools::SERVER_INSTRUCTIONS;
            },
        );
    }

    private function registerTwig(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event) {
            $event->sender->set('legs', LegsVariable::class);
        });

        Craft::$app->getView()->registerTwigExtension(new Extension());
    }

    /**
     * Editing affordances only.
     *
     * Rendering inside rich text is done by Craft's own ref-tag parsing — see
     * {@see Table::getRender()} — so these integrations exist purely to help an author write the
     * tag without typing it, and their absence costs nothing but convenience.
     */
    private function registerRichTextIntegrations(): void
    {
        // Purification happens on save, which can be a console request (a resave, a migration,
        // an element API write), so this one is not CP-only.
        (new richtext\PurifierSupport())->register();

        if (!Craft::$app->getRequest()->getIsCpRequest()) {
            return;
        }

        (new richtext\CkeditorIntegration())->register();
        (new richtext\RedactorIntegration())->register();
    }
}
