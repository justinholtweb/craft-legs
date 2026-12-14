<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Models;

use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\Support\Facades\HtmlSanitizers;
use Override;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Plugin settings.
 *
 * Nothing here is `required`: a required rule makes a settings save fail wholesale, so a fresh
 * install could not save *any* setting until that one field was filled in. Values are validated
 * for correctness when present instead.
 *
 * Keys are Legs 5's, so a site upgrading keeps its settings — except `purifierConfig`: Craft 6
 * has no HTML Purifier, so cells are cleaned by one of Craft's HTML sanitizers (`htmlSanitizer`)
 * and the old key is ignored.
 */
class Settings extends PluginSettings
{
    /** The largest custom sidebar SVG accepted, in bytes. */
    public const int MAX_SVG_BYTES = 20000;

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
     * On (the default) cells are sanitized and rendered as markup, so an author can put a link or
     * a `<strong>` in a cell. Off, cells are escaped on output and a cell that looks like markup
     * shows as text.
     */
    public bool $allowHtmlInCells = true;

    /**
     * Which of Craft's HTML sanitizers cleans cell markup, by name (`config/htmlsanitizer.php`, or
     * one a plugin registers). Null uses Craft's default — the one CKEditor fields use unless told
     * otherwise.
     */
    public ?string $htmlSanitizer = null;

    /** Defaults handed to every new table, as a {@see RenderOptions} array. */
    public array $defaultOptions = [];

    /**
     * Where the front-end download route lives, without leading or trailing slashes.
     *
     * A table still has to opt in one by one; this only decides the URL they hang off, so a site
     * whose own routes want `legs/…` can move them. Blank registers no route at all, leaving
     * `craft.legs.csv()` and friends as the only way out.
     */
    public ?string $exportPath = 'legs/export';

    /** How often a query-backed table may refresh itself, in seconds. Pro. */
    public int $refreshInterval = 3600;

    /** Whether saving an element refreshes query-backed tables that could contain it. Pro. */
    public bool $refreshOnElementSave = true;

    #[Override]
    public function getRules(): array
    {
        return [
            'navLabel' => ['nullable', 'string', 'max:64'],
            'navIcon' => ['nullable', 'string', 'max:64'],
            'navIconSvg' => ['nullable', 'string', 'max:'.self::MAX_SVG_BYTES],
            'registerCss' => ['boolean'],
            'registerJs' => ['boolean'],
            'allowHtmlInCells' => ['boolean'],
            'htmlSanitizer' => ['nullable', 'string'],
            'refreshInterval' => ['integer', 'min:0'],
            'refreshOnElementSave' => ['boolean'],
            // A path, not a URL: no scheme, no leading slash, no query string.
            'exportPath' => ['nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-_\/]*$/'],
        ];
    }

    #[Override]
    public function getMessages(): array
    {
        return [
            'exportPath.regex' => t('Use a path like legs/export: letters, numbers, dashes, underscores and slashes.', category: 'legs'),
        ];
    }

    #[Override]
    public function attributeLabels(): array
    {
        return [
            'navLabel' => t('Sidebar label', category: 'legs'),
            'navIcon' => t('Sidebar icon', category: 'legs'),
            'navIconSvg' => t('Custom SVG icon', category: 'legs'),
            'registerCss' => t('Register stylesheet', category: 'legs'),
            'registerJs' => t('Register runtime', category: 'legs'),
            'allowHtmlInCells' => t('Allow HTML in cells', category: 'legs'),
            'htmlSanitizer' => t('HTML sanitizer', category: 'legs'),
            'exportPath' => t('Front-end download path', category: 'legs'),
            'refreshInterval' => t('Refresh interval', category: 'legs'),
            'refreshOnElementSave' => t('Refresh on element save', category: 'legs'),
        ];
    }

    /**
     * Blank means "use the default", stored as null.
     */
    public function prepareForValidation(): void
    {
        foreach (['navLabel', 'navIcon', 'navIconSvg', 'htmlSanitizer'] as $attribute) {
            $value = trim((string) $this->$attribute);
            $this->$attribute = $value === '' ? null : $value;
        }
    }

    /**
     * The rules, then the checks that need the filesystem or Craft's registries.
     */
    #[Override]
    public function validate(array|string|null $attributeNames = null, bool $clearErrors = true, bool $throw = false): bool
    {
        $this->prepareForValidation();
        parent::validate($attributeNames, $clearErrors);

        $only = $attributeNames === null ? null : (array) $attributeNames;
        $runs = fn (string $attribute) => $only === null || in_array($attribute, $only, true);

        if ($runs('navIcon') && $this->navIcon !== null && ! $this->errors()->has('navIcon') && ! self::iconExists($this->navIcon)) {
            $this->errors()->add('navIcon', t('Choose an icon from the icon picker.', category: 'legs'));
        }

        if ($runs('navIconSvg') && $this->navIconSvg !== null && ! $this->errors()->has('navIconSvg') && ! self::isSvgMarkup($this->navIconSvg)) {
            $this->errors()->add('navIconSvg', t('Paste a single <svg> element.', category: 'legs'));
        }

        if ($runs('htmlSanitizer') && $this->htmlSanitizer !== null && ! $this->errors()->has('htmlSanitizer') && ! HtmlSanitizers::has($this->htmlSanitizer)) {
            $this->errors()->add('htmlSanitizer', t('There is no HTML sanitizer called “{name}”.', ['name' => $this->htmlSanitizer], category: 'legs'));
        }

        return $this->errors()->isEmpty();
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
        $path = trim((string) $this->exportPath, '/');

        return $path !== '' ? $path : null;
    }

    public function getDefaultRenderOptions(): RenderOptions
    {
        return RenderOptions::fromArray($this->defaultOptions ?: null);
    }

    /**
     * The sanitizer cells are cleaned with: the chosen one while it exists, Craft's default
     * otherwise — so a config file renamed after the setting was saved costs nothing but the
     * customisation.
     */
    public function sanitizerName(): string
    {
        if ($this->htmlSanitizer !== null && $this->htmlSanitizer !== '' && HtmlSanitizers::has($this->htmlSanitizer)) {
            return $this->htmlSanitizer;
        }

        return HtmlSanitizers::getDefaultDriver();
    }

    /**
     * Whether a name is one of the icons Craft's own icon picker offers. The sidebar is drawn by
     * Craft, from Craft's set.
     */
    public static function iconExists(string $name): bool
    {
        if ($name === '' || strlen($name) > 64 || ! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name)) {
            return false;
        }

        try {
            return is_file(Icons::resolveIconPath($name));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Whether the text is one `<svg>` element, optionally after an XML declaration, comments or a
     * doctype. Checked before the markup goes anywhere near `Html::svg()`, which would otherwise
     * read a string that is not markup as a file path.
     */
    public static function isSvgMarkup(string $svg): bool
    {
        $svg = trim($svg);

        if (! preg_match('/^(<\?xml[^>]*\?>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE[^>]*>\s*)?<svg[\s>]/is', $svg)
            || ! preg_match('/<\/svg>\s*$/i', $svg)
        ) {
            return false;
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument;
        // No network access, no entity expansion
        $loaded = $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded && $doc->documentElement !== null && strtolower($doc->documentElement->localName) === 'svg';
    }
}
