<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs;

use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\GarbageCollection\Actions\DeletePartialElements;
use CraftCms\Cms\GarbageCollection\Events\RunningGarbageCollection;
use CraftCms\Cms\Gql\Events\GqlSchemaComponentsResolving;
use CraftCms\Cms\Mcp\CapabilityRegistry;
use CraftCms\Cms\Mcp\Events\CollectingServerInstructions;
use CraftCms\Cms\Plugin\Plugin as BasePlugin;
use CraftCms\Cms\Support\Facades\HtmlSanitizers;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Twig\Events\TwigCreated;
use CraftCms\Cms\Twig\Variables\CraftVariable;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\IconPicker;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiControlTypes;
use CraftCms\Cms\User\Data\Permission;
use CraftCms\Cms\View\Events\TemplateGlobalsResolving;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\View\Compilers\BladeCompiler;
use JustinHoltWeb\Legs\Console\Commands\TablesExportCommand;
use JustinHoltWeb\Legs\Console\Commands\TablesImportCommand;
use JustinHoltWeb\Legs\Console\Commands\TablesListCommand;
use JustinHoltWeb\Legs\Console\Commands\TablesRefreshCommand;
use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Fields\TableField;
use JustinHoltWeb\Legs\Gql\Interfaces\TableInterface;
use JustinHoltWeb\Legs\Gql\Queries\TableQuery as GqlTableQuery;
use JustinHoltWeb\Legs\Gql\Scope;
use JustinHoltWeb\Legs\Mcp\LegsTools;
use JustinHoltWeb\Legs\Models\Settings;
use JustinHoltWeb\Legs\RichText\CkeditorIntegration;
use JustinHoltWeb\Legs\Services\Exporter;
use JustinHoltWeb\Legs\Services\Formulas;
use JustinHoltWeb\Legs\Services\Importer;
use JustinHoltWeb\Legs\Services\QuerySource;
use JustinHoltWeb\Legs\Services\Renderer;
use JustinHoltWeb\Legs\Services\Tables;
use JustinHoltWeb\Legs\Twig\Extension;
use JustinHoltWeb\Legs\Twig\LegsVariable;
use JustinHoltWeb\Legs\Ui\Controls\GridControl;
use Override;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Legs — build a table once, use it anywhere.
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const string EDITION_LITE = 'lite';

    public const string EDITION_PRO = 'pro';

    public const string PERMISSION_VIEW = 'legs:viewTables';

    public const string PERMISSION_MANAGE = 'legs:manageTables';

    public const string PERMISSION_DELETE = 'legs:deleteTables';

    /**
     * Legs 5's schema was 1.1.0; the bump runs the Craft 6 upgrade migration.
     */
    public string $schemaVersion = '6.0.0';

    /**
     * Sites upgrade from the last Legs 5 release, so its migrations are in place and
     * `database/migrations/Install.php` can describe the final schema.
     */
    public string $minVersionRequired = '5.2.1';

    public bool $hasCpSection = true;

    public bool $hasCpSettings = true;

    protected array $elementTypes = [
        Table::class,
    ];

    protected array $fieldTypes = [
        TableField::class,
    ];

    protected array $gqlTypes = [
        TableInterface::class,
    ];

    protected array $gqlQueries = [
        GqlTableQuery::class,
    ];

    protected array $commands = [
        TablesListCommand::class,
        TablesRefreshCommand::class,
        TablesExportCommand::class,
        TablesImportCommand::class,
    ];

    /**
     * The table template. A project's own `templates/_legs/table.twig` is found first, so a site
     * takes over the markup by creating that file.
     */
    protected array $siteTemplateRoots = [
        '_legs' => __DIR__.'/../resources/site',
    ];

    /** The grid control's registration and the editor's styles, on every CP page. */
    protected array $scripts = [
        __DIR__.'/../resources/js/legs-cp.js' => 'js/legs-cp.js',
    ];

    protected array $styles = [
        __DIR__.'/../resources/css/legs-cp.css' => 'css/legs-cp.css',
    ];

    /**
     * Loaded by URL rather than on every page: the grid editor's ES modules (the CP imports them
     * on demand), the CKEditor plugin, and the front-end runtime and stylesheet.
     */
    protected array $publishables = [
        __DIR__.'/../resources/modules' => 'modules',
        __DIR__.'/../resources/dist' => 'dist',
    ];

    /** @var list<class-string> One per request; the renderer's id counter has to be shared. */
    private const array SERVICES = [
        Tables::class, Renderer::class, Formulas::class, Importer::class, Exporter::class,
        QuerySource::class, LegsVariable::class,
    ];

    // Services, as Legs 5 exposed them (`$plugin->tables`). In new code, resolve the class from
    // the container.

    public Tables $tables { get => app(Tables::class); }

    public Renderer $renderer { get => app(Renderer::class); }

    public Formulas $formulas { get => app(Formulas::class); }

    public Importer $importer { get => app(Importer::class); }

    public Exporter $exporter { get => app(Exporter::class); }

    public QuerySource $querySource { get => app(QuerySource::class); }

    public static function editions(): array
    {
        return [
            self::EDITION_LITE,
            self::EDITION_PRO,
        ];
    }

    #[Override]
    protected static function createSettings(): Settings
    {
        return new Settings;
    }

    #[Override]
    public function register(): void
    {
        parent::register();

        foreach (self::SERVICES as $service) {
            $this->app->singleton($service);
        }
    }

    public function boot(CapabilityRegistry $capabilities, UiControlTypes $controlTypes): void
    {
        $this->app->bind(Settings::class, fn () => $this->getSettings());

        $controlTypes->register(GridControl::class);

        $this->bootTemplates();
        $this->bootGraphQl();
        $this->bootMcp($capabilities);

        app(QuerySource::class)->register();

        // Editing affordances only: the ref tag CKEditor inserts is what renders, through Craft's
        // own ref-tag parsing, so content written through it survives this integration's absence.
        app(CkeditorIntegration::class)->boot();

        Event::listen(RunningGarbageCollection::class, function (RunningGarbageCollection $event): void {
            $event->garbageCollection->runActions([
                [DeletePartialElements::class, ['elementType' => Table::class, 'table' => 'legs_tables']],
            ]);
        });
    }

    /** Whether the Pro feature set is available. Every edition check goes through here. */
    public function isPro(): bool
    {
        return $this->is(self::EDITION_PRO, '>=');
    }

    /**
     * A front-end file's URL, versioned by the plugin version *and* the file's modification time:
     * an ES module is cached far more stubbornly than a script tag, and a URL that stays the same
     * while its contents change keeps browsers running the old module.
     */
    public function runtimeUrl(string $file): string
    {
        return $this->asset('dist/'.$file).'?v='.$this->assetVersion(__DIR__.'/../resources/dist/'.$file);
    }

    /** A CP module's URL, versioned the same way. */
    public function moduleUrl(string $file): string
    {
        return $this->asset('modules/'.$file).'?v='.$this->assetVersion(__DIR__.'/../resources/modules/'.$file);
    }

    private function assetVersion(string $path): string
    {
        return substr(md5($this->version.'|'.(is_file($path) ? (string) filemtime($path) : '')), 0, 10);
    }

    // Control panel
    // -------------------------------------------------------------------------

    #[Override]
    public function getCpNavItem(): NavItem|array|null
    {
        $item = parent::getCpNavItem();

        if (! $item instanceof NavItem) {
            return $item;
        }

        $subnav = [
            new NavItem()->label(t('Tables', category: 'legs'))->href('legs/tables'),
        ];

        if (currentUser()?->isAdmin()) {
            $subnav[] = new NavItem()->label(t('Settings', category: 'legs'))->href('settings/plugins/legs');
        }

        $item->label(t('Legs', category: 'legs'))->href('legs/tables')->subnav($subnav);

        return $this->customiseNavItem($item, $this->getSettings());
    }

    /**
     * The sidebar label and icon from settings: label, then pasted SVG (sanitized every time it's
     * drawn), then an icon name, then Legs' own icon. Craft's own Settings → Control Panel
     * Navigation overrides win, because Craft applies them afterwards. A bad value never takes the
     * nav down.
     */
    public function customiseNavItem(NavItem $item, Settings $settings): NavItem
    {
        $label = trim((string) $settings->navLabel);

        if ($label !== '') {
            $item->label($label);
        }

        $svg = trim((string) $settings->navIconSvg);
        $icon = trim((string) $settings->navIcon);

        try {
            if ($svg !== '' && Settings::isSvgMarkup($svg)) {
                $sanitized = Html::svg($svg, sanitize: true, namespace: true);

                if ($sanitized !== '') {
                    return $item->iconSvg($sanitized)->icon(null);
                }
            }

            if ($icon !== '' && Settings::iconExists($icon)) {
                return $item->icon($icon)->iconSvg(null);
            }
        } catch (Throwable $e) {
            Log::warning('Legs couldn’t draw the custom nav icon: '.$e->getMessage());
        }

        return $item;
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        $sanitizers = array_map(
            static fn (string $name) => ['label' => $name, 'value' => $name],
            HtmlSanitizers::names(),
        );

        $nodes = [
            Heading::make('legs-cp', t('Control Panel', category: 'legs'))
                ->description(t('How Legs appears in the sidebar. An override set in Settings → Control Panel Navigation takes precedence over these.', category: 'legs')),
            Field::make(t('Sidebar label', category: 'legs'), Text::make('navLabel')->placeholder('Legs')->maxLength(64))
                ->instructions(t('Leave empty for “Legs”.', category: 'legs')),
            Field::make(t('Sidebar icon', category: 'legs'), IconPicker::make('navIcon'))
                ->instructions(t('Leave empty for Legs’ own icon.', category: 'legs')),
            Field::make(t('Custom SVG icon', category: 'legs'), Textarea::make('navIconSvg')->rows(4)->monospace())
                ->instructions(t('Optional. Paste one `<svg>` element to use instead of the icon above. It’s sanitized every time it’s drawn; a single-color icon using `currentColor` matches the rest of the sidebar.', category: 'legs')),

            Heading::make('legs-assets', t('Front-end assets', category: 'legs')),
            Field::make(t('Register the stylesheet', category: 'legs'), Lightswitch::make('registerCss'))
                ->instructions(t('Legs adds its own small stylesheet when a table renders. Turn this off if you style tables yourself — the markup and the runtime work without it.', category: 'legs')),
            Field::make(t('Register the runtime', category: 'legs'), Lightswitch::make('registerJs'))
                ->instructions(t('The JavaScript that sorts, searches and pages a table. Only loaded on pages where a table actually needs it.', category: 'legs')),

            Heading::make('legs-cells', t('Cell content', category: 'legs')),
            Field::make(t('Allow HTML in cells', category: 'legs'), Lightswitch::make('allowHtmlInCells'))
                ->instructions(t('On, a cell may hold a link or bold text, sanitized whenever it is shown. Off, a cell that looks like markup is shown as text.', category: 'legs')),
            Field::make(t('HTML sanitizer', category: 'legs'), Choice::make('htmlSanitizer')->options($sanitizers)->placeholder(t('Craft’s default', category: 'legs')))
                ->instructions(t('Which of Craft’s HTML sanitizers cleans cell markup — the same ones CKEditor fields choose from (`config/htmlsanitizer.php`).', category: 'legs')),

            Heading::make('legs-downloads', t('Front-end downloads', category: 'legs')),
            Field::make(t('Download path', category: 'legs'), Text::make('exportPath')->placeholder('legs/export')->monospace())
                ->instructions(t('Where `/legs/export/prices/csv` style links live. Each table still has to be marked downloadable on its own — this only decides the URL. Leave blank to register no route at all.', category: 'legs')),
        ];

        if ($this->isPro()) {
            $nodes[] = Heading::make('legs-query', t('Tables built from element queries', category: 'legs'));
            $nodes[] = Field::make(t('Refresh when elements are saved', category: 'legs'), Lightswitch::make('refreshOnElementSave'))
                ->instructions(t('Saving an element queues a rebuild of every query table that could contain it, collapsed so a bulk resave costs one rebuild rather than hundreds. Off, rebuild them with `php artisan legs:tables:refresh` on a schedule.', category: 'legs'));
        }

        return Ui::make($nodes);
    }

    #[Override]
    protected function getPermissions(): array
    {
        return [
            new Permission(
                key: self::PERMISSION_VIEW,
                label: t('View tables', category: 'legs'),
                nested: collect([
                    new Permission(
                        key: self::PERMISSION_MANAGE,
                        label: t('Create and edit tables', category: 'legs'),
                    ),
                    new Permission(
                        key: self::PERMISSION_DELETE,
                        label: t('Delete tables', category: 'legs'),
                    ),
                ]),
            ),
        ];
    }

    // -------------------------------------------------------------------------

    /**
     * `craft.legs` and a `legs` global in Twig, `$legs` and `@legs(…)` in Blade, and the `legs`
     * filter and function in Twig — all doors onto {@see LegsVariable}.
     */
    private function bootTemplates(): void
    {
        CraftVariable::macro('legs', fn () => app(LegsVariable::class));

        Event::listen(TemplateGlobalsResolving::class, function (TemplateGlobalsResolving $event): void {
            $event->globals['legs'] ??= app(LegsVariable::class);
        });

        Event::listen(TwigCreated::class, function (TwigCreated $event): void {
            if ($event->templateMode === TemplateMode::Site) {
                $event->twig->addExtension(new Extension);
            }
        });

        $this->callAfterResolving('blade.compiler', function (BladeCompiler $blade): void {
            // `@legs('prices')`, `@legs($entry->spec, ['compact' => true])`
            $blade->directive('legs', fn (string $expression) => "<?php echo app(\\JustinHoltWeb\\Legs\\Twig\\LegsVariable::class)->render({$expression}); ?>");
        });
    }

    /**
     * `legsTables` / `legsTable` / `legsTableCount`, the `LegsTable` type, and the schema
     * components that grant them: the whole library, or one table at a time.
     *
     * Not an edition feature — a headless site needs to read its tables as much as a Twig one.
     */
    private function bootGraphQl(): void
    {
        Event::listen(GqlSchemaComponentsResolving::class, function (GqlSchemaComponentsResolving $event): void {
            $components = [
                Scope::COMPONENT.'.'.Scope::ALL.':read' => [
                    'label' => t('Query for all tables, including ones created later', category: 'legs'),
                ],
            ];

            try {
                foreach (app(Tables::class)->getAllTables((int) Sites::getPrimarySite()->id) as $table) {
                    $components[Scope::COMPONENT.'.'.$table->uid.':read'] = [
                        'label' => t('Query for the “{name}” table', ['name' => $table->getUiLabel()], category: 'legs'),
                    ];
                }
            } catch (Throwable) {
                // Before the tables exist (mid-install), the all-tables grant is enough to show.
            }

            $event->queries[t('Legs tables', category: 'legs')] = $components;
        });
    }

    /**
     * Legs' tools on Craft's MCP server (`php artisan craft:mcp:serve`, or HTTP), and a line in
     * the instructions every client gets on connect saying how a table gets into rich text. Legs
     * fields describe themselves to core's `elements_*` tools through their own interfaces.
     */
    private function bootMcp(CapabilityRegistry $capabilities): void
    {
        $capabilities->register(LegsTools::class);

        Event::listen(CollectingServerInstructions::class, function (CollectingServerInstructions $event): void {
            $event->instructions[] = LegsTools::SERVER_INSTRUCTIONS;
        });
    }
}
