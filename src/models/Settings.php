<?php

namespace justinholtweb\legs\models;

use Craft;
use craft\base\Model;

/**
 * Plugin settings.
 *
 * Nothing here is `required`: a required rule makes `savePluginSettings()` fail wholesale, so a
 * fresh install could not save *any* setting until that one field was filled in. Values are
 * validated for correctness when present instead.
 */
class Settings extends Model
{
    /** The largest custom sidebar SVG accepted, in bytes. */
    public const MAX_SVG_BYTES = 20000;

    /** The control panel sidebar label. Empty uses "Legs". */
    public ?string $navLabel = null;

    /** The control panel sidebar icon: a name from Craft's icon picker (e.g. `table`). */
    public ?string $navIcon = null;

    /** Raw SVG for the sidebar icon. Wins over `navIcon`. Stored as entered and sanitized every time it's drawn. */
    public ?string $navIconSvg = null;

    /** Whether Legs registers its own stylesheet when a table renders. */
    public bool $registerCss = true;

    /** Whether Legs registers the front-end runtime when a table needs one. */
    public bool $registerJs = true;

    /**
     * Whether cell content may contain HTML.
     *
     * On (the default) cells are purified on save and rendered as markup, so an author can put a
     * link or a `<strong>` in a cell. Off, cells are escaped on output and a cell that looks like
     * markup shows as text.
     */
    public bool $allowHtmlInCells = true;

    /** An HTML Purifier config file in `config/htmlpurifier/`, without the extension. */
    public ?string $purifierConfig = null;

    /** Defaults handed to every new table, as a {@see RenderOptions} array. */
    public array $defaultOptions = [];

    /**
     * Where the front-end download route lives, without leading or trailing slashes.
     *
     * A table still has to opt in one by one; this only decides the URL they hang off, so a site
     * whose own routes want `legs/…` can move them. Blank registers no route at all, leaving
     * `craft.legs.csv()` and friends as the only way out — which is the right answer for a site
     * that wants downloads to go through its own controller.
     */
    public ?string $exportPath = 'legs/export';

    /** How often a query-backed table may refresh itself, in seconds. Pro. */
    public int $refreshInterval = 3600;

    /** Whether saving an element refreshes query-backed tables that could contain it. Pro. */
    public bool $refreshOnElementSave = true;

    public function defineRules(): array
    {
        return [
            [['registerCss', 'registerJs', 'allowHtmlInCells', 'refreshOnElementSave'], 'boolean'],
            [['refreshInterval'], 'integer', 'min' => 0],
            [['purifierConfig', 'exportPath'], 'string'],
            // A path, not a URL: no scheme, no leading slash, no query string.
            [['exportPath'], 'match', 'pattern' => '/^[A-Za-z0-9][A-Za-z0-9\-_\/]*$/', 'skipOnEmpty' => true],
            [['defaultOptions'], 'safe'],
            [['navLabel', 'navIcon', 'navIconSvg'], 'trim'],
            [['navLabel'], 'string', 'max' => 64],
            [['navIcon'], 'validateNavIcon', 'skipOnEmpty' => true],
            [['navIconSvg'], 'string', 'max' => self::MAX_SVG_BYTES],
            [['navIconSvg'], 'validateNavIconSvg', 'skipOnEmpty' => true],
        ];
    }

    public function validateNavIcon(string $attribute): void
    {
        if (!self::iconExists((string)$this->$attribute)) {
            $this->addError($attribute, Craft::t('legs', 'Choose an icon from the icon picker.'));
        }
    }

    public function validateNavIconSvg(string $attribute): void
    {
        if (!self::isSvgMarkup((string)$this->$attribute)) {
            $this->addError($attribute, Craft::t('legs', 'Paste a single <svg> element.'));
        }
    }

    /**
     * Whether an icon name is one of Craft's bundled icons (the set the icon picker offers).
     */
    public static function iconExists(string $name): bool
    {
        if ($name === '' || strlen($name) > 64 || !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name)) {
            return false;
        }

        foreach (["@appicons/$name.svg", "@app/icons/solid/$name.svg", "@app/icons/custom-icons/$name.svg"] as $alias) {
            $path = Craft::getAlias($alias, false);

            if (is_string($path) && is_file($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the text is one `<svg>` element, optionally after an XML declaration, comments or a
     * doctype. Checked before the markup goes anywhere near `Html::svg()`, which would otherwise
     * treat a non-SVG string as a file path.
     */
    public static function isSvgMarkup(string $svg): bool
    {
        $svg = trim($svg);

        if (!preg_match('/^(<\?xml[^>]*\?>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE[^>]*>\s*)?<svg[\s>]/is', $svg)
            || !preg_match('/<\/svg>\s*$/i', $svg)
        ) {
            return false;
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        // No network access, no entity expansion
        $loaded = $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded && $doc->documentElement !== null && strtolower($doc->documentElement->localName) === 'svg';
    }

    public function attributeLabels(): array
    {
        return [
            'registerCss' => Craft::t('legs', 'Register stylesheet'),
            'registerJs' => Craft::t('legs', 'Register runtime'),
            'allowHtmlInCells' => Craft::t('legs', 'Allow HTML in cells'),
            'purifierConfig' => Craft::t('legs', 'HTML Purifier config'),
            'exportPath' => Craft::t('legs', 'Front-end download path'),
            'refreshInterval' => Craft::t('legs', 'Refresh interval'),
            'refreshOnElementSave' => Craft::t('legs', 'Refresh on element save'),
            'navLabel' => Craft::t('legs', 'Sidebar label'),
            'navIcon' => Craft::t('legs', 'Sidebar icon'),
            'navIconSvg' => Craft::t('legs', 'Custom SVG icon'),
        ];
    }

    /**
     * The export path with the slashes trimmed off, or null when there is to be no route.
     *
     * Not `getExportPath()`, and not `exportPath()` beside the property of that name: Twig
     * resolves a bare method before a property, so either spelling would make
     * `settings.exportPath` mean something different in a template than it does in PHP.
     */
    public function normalizedExportPath(): ?string
    {
        $path = trim((string)$this->exportPath, '/');

        return $path !== '' ? $path : null;
    }

    public function getDefaultRenderOptions(): RenderOptions
    {
        return RenderOptions::fromArray($this->defaultOptions ?: null);
    }
}
